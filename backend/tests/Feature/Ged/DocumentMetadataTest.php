<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use App\Enums\TestStatus;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Métadonnées, recherche, versions et rétention de la GED (ged-chiffree-8,
 * 11.11) : commentaires et mots-clés en clair pour tous les intervenants,
 * recherche limitée aux métadonnées, nouvelle version chiffrée pour les
 * détenteurs avec historique lisible, purge de toutes les versions à la
 * demande ou à l'échéance de rétention, auditée.
 */
class DocumentMetadataTest extends TestCase
{
	use GedFixtures;
	use RefreshDatabase;

	/**
	 * Dépose une nouvelle version d'un document, chiffrée pour l'équipe.
	 *
	 * @param string $id Version courante.
	 * @param string $blob Blob « chiffré » simulé.
	 * @return string Identifiant de la nouvelle version.
	 */
	private function newVersion(string $id, string $blob): string
	{
		$response = $this->postJson("/api/v1/documents/{$id}/versions", [
			'name' => 'capture écran v2.png',
			'mime' => 'image/png',
			'plain_size' => strlen($blob) - 100,
			'schema_crypto' => 'openpgp-v6/seipd2-aes256-gcm',
		])->assertCreated()->assertJsonCount(2, 'data.recipients');
		$version = (string) $response->json('data.id');
		$this->sendPart($version, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$version}/complete", $this->completion($blob))->assertOk()
			->assertJsonPath('data.version', 2);

		return $version;
	}

	/**
	 * Commentaires et mots-clés : ajoutés par les intervenants, retirés par
	 * l'auteur ou la direction ; la recherche porte sur les métadonnées seules.
	 *
	 * @return void
	 */
	public function test_comments_keywords_and_metadata_search(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$other = $this->deposit(random_bytes(512));

		$comment = $this->postJson("/api/v1/documents/{$id}/comments", ['body' => 'Capture du panneau d’administration exposé'])
			->assertCreated()->assertJsonPath('data.author', $this->tester->name)->json('data.id');
		$this->putJson("/api/v1/documents/{$id}/keywords", ['keywords' => ['Admin', ' exposition', 'admin']])
			->assertOk()->assertJsonPath('data.keywords', ['admin', 'exposition']);
		$this->assertTrue(AuditEvent::query()->where('action', 'document.updated')->exists());

		$this->getJson("/api/v1/tests/{$this->test->id}/documents?search=EXPOSITION")->assertOk()
			->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
			->assertJsonPath('data.0.keywords', ['admin', 'exposition'])
			->assertJsonPath('data.0.comments_count', 1);
		$this->getJson("/api/v1/tests/{$this->test->id}/documents?search=panneau")->assertJsonCount(1, 'data');
		$this->getJson("/api/v1/tests/{$this->test->id}/documents?search=capture")->assertJsonCount(2, 'data');
		$this->getJson("/api/v1/tests/{$this->test->id}/documents?search=100%25")->assertJsonCount(0, 'data');
		$this->assertNotSame($id, $other);

		// Le chef de projet retire un commentaire d'autrui ; un client sans accès ne le voit pas.
		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->getJson("/api/v1/documents/{$id}/comments")->assertForbidden();
		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/documents/{$id}/comments")->assertOk()->assertJsonPath('data.0.can_delete', true);
		$this->deleteJson("/api/v1/document-comments/{$comment}")->assertNoContent();
	}

	/**
	 * Nouvelle version : chiffrée pour les détenteurs, la liste montre la
	 * dernière, l'historique garde les deux lisibles ; une purge efface tout.
	 *
	 * @return void
	 */
	public function test_versions_keep_a_readable_history_and_are_purged_together(): void
	{
		Sanctum::actingAs($this->tester);
		$first = random_bytes(512);
		$id = $this->deposit($first);
		$this->putJson("/api/v1/documents/{$id}/keywords", ['keywords' => ['scan']])->assertOk();

		// Le trousseau doit couvrir exactement les détenteurs de la version courante.
		$blob = random_bytes(600);
		$session = $this->postJson("/api/v1/documents/{$id}/versions", [
			'name' => 'v2.png', 'mime' => 'image/png', 'plain_size' => 500, 'schema_crypto' => 'openpgp-v6/seipd2-aes256-gcm',
		])->assertCreated()->json('data.id');
		$this->sendPart($session, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$session}/complete", $this->completion($blob, ['keyring' => [
			['user_id' => $this->tester->id, 'pkesk' => base64_encode('seul')],
		]]))->assertUnprocessable()->assertJsonValidationErrors('keyring', 'details');

		$second = random_bytes(512);
		$version = $this->newVersion($id, $second);
		$this->postJson("/api/v1/documents/{$id}/versions", ['name' => 'x', 'mime' => 'image/png', 'plain_size' => 1, 'schema_crypto' => 'openpgp-v6/seipd2-aes256-gcm'])
			->assertStatus(409);

		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.id', $version)
			->assertJsonPath('data.0.group_id', $id)
			->assertJsonPath('data.0.keywords', ['scan'])
			->assertJsonPath('data.0.links.0.type', 'test');
		$this->getJson("/api/v1/documents/{$version}/versions")->assertOk()
			->assertJsonCount(2, 'data')
			->assertJsonPath('data.0.version', 2)
			->assertJsonPath('data.1.superseded', true);
		$this->assertSame($first, $this->get("/api/v1/documents/{$id}/blob")->streamedContent());
		$this->assertSame($second, $this->get("/api/v1/documents/{$version}/blob")->streamedContent());

		$paths = Document::query()->whereIn('id', [$id, $version])->pluck('storage_path');
		$this->deleteJson("/api/v1/documents/{$version}")->assertNoContent();
		$this->assertSame(0, Document::query()->count());
		foreach ($paths as $path) {
			$this->assertFalse(Document::disk()->exists($path));
		}
		$this->assertSame(2, AuditEvent::query()->where('action', 'document.purged')->sole()->before['versions'] ?? null);
	}

	/**
	 * Rétention : comptée depuis la fin prévue, à défaut depuis le passage en
	 * Terminé, durée de l'organisation ; purge planifiée et auditée.
	 *
	 * @return void
	 */
	public function test_documents_are_purged_once_the_retention_has_expired(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));

		// Fin inconnue : aucune échéance.
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertJsonPath('meta.retention_until', null);
		$this->artisan('suivi:purge-retention')->assertSuccessful();
		$this->assertDatabaseHas('documents', ['id' => $id]);

		// Passage en Terminé : échéance à 24 mois.
		$this->test->changeStatus(TestStatus::Done, $this->manager, null);
		$this->assertNotNull($this->test->refresh()->done_at);
		$this->travel(23)->months();
		$this->artisan('suivi:purge-retention')->assertSuccessful();
		$this->assertDatabaseHas('documents', ['id' => $id]);

		// L'administrateur raccourcit la rétention de l'organisation : purge.
		Sanctum::actingAs($this->manager);
		$this->patchJson("/api/v1/tenants/{$this->client->id}", ['retention_months' => 12])->assertForbidden();
		Sanctum::actingAs(User::factory()->create(['is_instance_admin' => true]));
		$this->patchJson("/api/v1/tenants/{$this->client->id}", ['retention_months' => 12])->assertOk()
			->assertJsonPath('data.retention_months', 12);
		$this->artisan('suivi:purge-retention')->assertSuccessful();
		$this->assertDatabaseMissing('documents', ['id' => $id]);
		$this->assertSame('retention', AuditEvent::query()->where('action', 'document.purged')->sole()->before['reason'] ?? null);
	}
}
