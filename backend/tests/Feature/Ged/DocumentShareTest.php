<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Partage de CEK piloté par ACL (ged-chiffree-5, 11.11, 13.05) : une ACL
 * accordée ouvre une demande, le document est visible mais non déchiffrable
 * jusqu'à ce qu'un détenteur confirme le partage ; l'affectation d'un membre
 * ouvre un partage groupé de tout le test.
 */
class DocumentShareTest extends TestCase
{
	use GedFixtures;
	use RefreshDatabase;

	/**
	 * Le chef de projet ouvre un document au client final : visible sans clé,
	 * puis lisible une fois le partage confirmé par un détenteur.
	 *
	 * @return void
	 */
	public function test_an_acl_opens_a_share_request_served_by_a_holder(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$other = $this->deposit(random_bytes(256));
		$client = $this->member(TenantRole::Client);

		// Avant l'ACL : rien pour le client final.
		Sanctum::actingAs($client);
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()->assertJsonCount(0, 'data');
		$this->getJson("/api/v1/documents/{$id}")->assertForbidden();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/documents/{$id}/access")->assertOk()
			->assertJsonPath('data.candidates.0.user_id', $client->id)
			->assertJsonCount(0, 'data.granted');
		$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $client->id])->assertCreated();
		$this->assertTrue(AuditEvent::query()->where('action', 'document.access_granted')->exists());

		// Visible mais non déchiffrable ; l'autre document reste caché.
		Sanctum::actingAs($client);
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.id', $id)
			->assertJsonPath('data.0.has_key', false);
		$this->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('data.pkesk', null);
		$this->getJson("/api/v1/documents/{$other}")->assertForbidden();
		// Le bénéficiaire ne se voit pas proposer sa propre demande.
		$this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()->assertJsonCount(0, 'data');

		// Le détenteur voit la demande, avec la clé publique et l'empreinte du bénéficiaire.
		Sanctum::actingAs($this->tester);
		$request = $this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.scope', 'document')
			->assertJsonPath('data.0.beneficiary.key_fingerprint', $client->key_fingerprint)
			->assertJsonPath('data.0.documents.0.id', $id)
			->assertJsonPath('data.0.documents.0.pkesk', base64_encode('pkesk-testeur'))
			->json('data.0.id');

		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('pkesk-client')],
		]])->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.remaining', 0);
		$this->assertTrue(AuditEvent::query()->where('action', 'document.shared')->exists());

		Sanctum::actingAs($client);
		$this->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('data.pkesk', base64_encode('pkesk-client'));
		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()->assertJsonCount(0, 'data');
		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('encore')],
		]])->assertConflict();
	}

	/**
	 * Seul un chef de projet (ou un administrateur) accorde une ACL, et
	 * seulement à un compte de l'organisation qui n'a pas déjà droit au document.
	 *
	 * @return void
	 */
	public function test_only_managers_grant_and_only_to_new_tenant_accounts(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$client = $this->member(TenantRole::Client);

		$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $client->id])->assertForbidden();

		Sanctum::actingAs($this->manager);
		$stranger = User::factory()->create();
		foreach ([$stranger->id, $this->tester->id, 999999] as $userId) {
			$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $userId])
				->assertUnprocessable()
				->assertJsonValidationErrors('user_id', 'details');
		}
	}

	/**
	 * Seul un détenteur sert une demande, et seulement pour les documents
	 * demandés : un compte sans entrée de trousseau est refusé.
	 *
	 * @return void
	 */
	public function test_only_a_holder_completes_a_request(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$other = $this->deposit(random_bytes(256));
		$client = $this->member(TenantRole::Client);
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $client->id])->assertCreated();
		Sanctum::actingAs($this->tester);
		$request = $this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->json('data.0.id');

		// Document hors de la demande (le client n'y a pas droit).
		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $other, 'pkesk' => base64_encode('x')],
		]])->assertUnprocessable()->assertJsonValidationErrors('entries', 'details');

		// Un compte de l'organisation qui n'est pas détenteur.
		Sanctum::actingAs($this->member(TenantRole::ProjectManager));
		$this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()->assertJsonCount(0, 'data');
		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('x')],
		]])->assertUnprocessable();

		// Le client lui-même ne peut pas s'ajouter au trousseau.
		Sanctum::actingAs($client);
		$this->postJson("/api/v1/share-requests/{$request}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('x')],
		]])->assertUnprocessable();
	}

	/**
	 * Affecter un membre à un test qui a des documents ouvre une seule demande
	 * groupée ; un détenteur la sert pour tous les documents à la fois.
	 *
	 * @return void
	 */
	public function test_assigning_a_member_opens_one_grouped_request(): void
	{
		Sanctum::actingAs($this->tester);
		$first = $this->deposit(random_bytes(512));
		$second = $this->deposit(random_bytes(256));
		$newcomer = $this->member(TenantRole::Tester);

		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/tests/{$this->test->id}/members", ['user_id' => $newcomer->id])->assertCreated();

		Sanctum::actingAs($newcomer);
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()
			->assertJsonCount(2, 'data')
			->assertJsonPath('data.0.has_key', false);

		Sanctum::actingAs($this->manager);
		$requests = $this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.scope', 'test')
			->assertJsonCount(2, 'data.0.documents');
		$this->postJson('/api/v1/share-requests/' . $requests->json('data.0.id') . '/complete', ['entries' => [
			['document_id' => $first, 'pkesk' => base64_encode('a')],
			['document_id' => $second, 'pkesk' => base64_encode('b')],
		]])->assertOk()->assertJsonPath('data.status', 'done');

		Sanctum::actingAs($newcomer);
		$this->getJson("/api/v1/documents/{$second}")->assertOk()->assertJsonPath('data.pkesk', base64_encode('b'));
	}

	/**
	 * Un test sans document n'ouvre aucune demande à l'affectation.
	 *
	 * @return void
	 */
	public function test_assigning_a_member_to_an_empty_test_opens_nothing(): void
	{
		$newcomer = $this->member(TenantRole::Tester);
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/tests/{$this->test->id}/members", ['user_id' => $newcomer->id])->assertCreated();

		$this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->assertOk()->assertJsonCount(0, 'data');
		$this->assertDatabaseCount('share_requests', 0);
	}
}
