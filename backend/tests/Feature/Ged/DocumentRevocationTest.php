<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Révocation de l'accès à un document (ged-chiffree-6, 11.11) : douce (ACL et
 * entrée de trousseau supprimées) ou forte (en plus, nouveau blob chiffré avec
 * une nouvelle CEK et nouveau trousseau, sous le même identifiant), auditée.
 */
class DocumentRevocationTest extends TestCase
{
	use GedFixtures;
	use RefreshDatabase;

	/**
	 * Dépose un document, l'ouvre au client final et lui partage la CEK.
	 *
	 * @return array{0: string, 1: User}
	 */
	private function sharedWithClient(): array
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$client = $this->member(TenantRole::Client);
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $client->id])->assertCreated();
		$request = $this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->json('data.0.id');
		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('pkesk-client')],
		]])->assertOk();

		return [$id, $client];
	}

	/**
	 * Révocation douce : plus d'ACL ni d'entrée de trousseau, blob inchangé.
	 *
	 * @return void
	 */
	public function test_a_soft_revocation_removes_the_access_and_the_entry(): void
	{
		[$id, $client] = $this->sharedWithClient();
		$hash = Document::query()->findOrFail($id)->cipher_hash;

		$this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'soft'])
			->assertOk()->assertJsonPath('data.mode', 'soft');

		$this->assertDatabaseMissing('document_access', ['document_id' => $id, 'user_id' => $client->id]);
		$this->assertDatabaseMissing('keyring_entries', ['document_id' => $id, 'user_id' => $client->id]);
		$this->assertSame($hash, Document::query()->findOrFail($id)->cipher_hash);
		$this->assertTrue(AuditEvent::query()->where('action', 'document.revoked')->exists());

		Sanctum::actingAs($client);
		$this->getJson("/api/v1/documents/{$id}")->assertForbidden();
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()->assertJsonCount(0, 'data');
	}

	/**
	 * Révocation forte : accès coupé aussitôt, puis rechiffrement par le
	 * révocateur ; le nouveau blob et le nouveau trousseau remplacent les
	 * anciens sous le même identifiant, l'ancien blob est supprimé.
	 *
	 * @return void
	 */
	public function test_a_strong_revocation_rekeys_the_document(): void
	{
		[$id, $client] = $this->sharedWithClient();
		$oldPath = Document::query()->findOrFail($id)->storage_path;

		$response = $this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'strong'])
			->assertCreated()
			->assertJsonPath('data.mode', 'strong')
			->assertJsonCount(2, 'data.recipients');
		$this->assertDatabaseMissing('keyring_entries', ['document_id' => $id, 'user_id' => $client->id]);
		$replacement = (string) $response->json('data.replacement.id');

		// La session de remplacement n'apparaît pas dans la liste.
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()->assertJsonCount(1, 'data');

		$blob = random_bytes(512);
		$this->sendPart($replacement, 0, $blob)->assertOk();
		// Le trousseau doit couvrir exactement les détenteurs restants.
		$this->postJson("/api/v1/documents/{$replacement}/complete", $this->completion($blob, ['keyring' => [
			['user_id' => $this->manager->id, 'pkesk' => base64_encode('n1')],
			['user_id' => $client->id, 'pkesk' => base64_encode('n2')],
		]]))->assertUnprocessable()->assertJsonValidationErrors('keyring', 'details');
		$this->postJson("/api/v1/documents/{$replacement}/complete", $this->completion($blob, ['keyring' => [
			['user_id' => $this->manager->id, 'pkesk' => base64_encode('nouvelle-chef')],
			['user_id' => $this->tester->id, 'pkesk' => base64_encode('nouvelle-testeur')],
		]]))->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.cipher_hash', hash('sha256', $blob));

		$this->assertDatabaseMissing('documents', ['id' => $replacement]);
		$this->assertFalse(Document::disk()->exists($oldPath));
		$this->assertSame($blob, $this->get("/api/v1/documents/{$id}/blob")->streamedContent());
		$this->getJson("/api/v1/documents/{$id}")->assertJsonPath('data.pkesk', base64_encode('nouvelle-chef'));
		$this->assertTrue(AuditEvent::query()->where('action', 'document.rekeyed')->exists());
	}

	/**
	 * Seuls le chef de projet, un administrateur ou le propriétaire révoquent ;
	 * la révocation forte exige de détenir la clé ; seul un accès ouvert par
	 * une ACL se révoque ici.
	 *
	 * @return void
	 */
	public function test_revocation_rights_and_limits(): void
	{
		[$id, $client] = $this->sharedWithClient();

		Sanctum::actingAs($client);
		$this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'soft'])->assertForbidden();

		// Un chef de projet sans la clé ne peut pas rechiffrer.
		Sanctum::actingAs($this->member(TenantRole::ProjectManager));
		$this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'strong'])
			->assertUnprocessable()->assertJsonValidationErrors('mode', 'details');
		$this->assertDatabaseHas('keyring_entries', ['document_id' => $id, 'user_id' => $client->id]);

		// Un membre de l'équipe n'a pas d'ACL : son départ relève de ged-chiffree-9.
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $this->tester->id, 'mode' => 'soft'])
			->assertUnprocessable()->assertJsonValidationErrors('user_id', 'details');
		$this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'partielle'])
			->assertUnprocessable();
	}
}
