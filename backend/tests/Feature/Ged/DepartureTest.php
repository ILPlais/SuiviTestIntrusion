<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use App\Enums\TestStatus;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\KeyringEntry;
use App\Models\ReencryptionItem;
use App\Models\ReencryptionRequest;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Départ d'un utilisateur (ged-chiffree-9, 11.11, 13.05), avec plusieurs
 * comptes : révocation douce immédiate côté serveur, rechiffrement demandé
 * pour les tests ouverts (propriétaire d'abord, puis tous les détenteurs
 * après relance), révocation douce seule pour un test validé, propriété
 * transférée, dernier détenteur confirmé explicitement et purge.
 */
class DepartureTest extends TestCase
{
	use GedFixtures;
	use RefreshDatabase;

	/**
	 * Administrateur d'instance.
	 *
	 * @return User
	 */
	private function admin(): User
	{
		return User::factory()->create(['is_instance_admin' => true]);
	}

	/**
	 * Dépose un document au nom du testeur (propriétaire), chiffré pour l'équipe.
	 *
	 * @return string Identifiant du document.
	 */
	private function testerDocument(): string
	{
		Sanctum::actingAs($this->tester);

		return $this->deposit(random_bytes(512));
	}

	/**
	 * Rechiffre un document à partir d'un élément en attente, pour les
	 * détenteurs donnés.
	 *
	 * @param string $itemId Élément de rechiffrement.
	 * @param list<User> $holders Détenteurs restants.
	 * @return void
	 */
	private function rekey(string $itemId, array $holders): void
	{
		$response = $this->postJson("/api/v1/reencryption-items/{$itemId}/replacement")->assertCreated()
			->assertJsonCount(count($holders), 'data.recipients');
		$replacement = (string) $response->json('data.replacement.id');
		$blob = random_bytes(512);
		$this->sendPart($replacement, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$replacement}/complete", $this->completion($blob, ['keyring' => array_map(
			fn (User $holder) => ['user_id' => $holder->id, 'pkesk' => base64_encode("nouvelle-{$holder->id}")],
			$holders,
		)]))->assertOk();
	}

	/**
	 * Suppression d'un compte : impact affiché, propriété transférée au chef
	 * de projet à la désactivation, entrées retirées sans navigateur, puis
	 * rechiffrement par le nouveau propriétaire qui solde la demande.
	 *
	 * @return void
	 */
	public function test_deleting_an_account_revokes_and_requests_a_rekey(): void
	{
		$id = $this->testerDocument();
		$admin = $this->admin();
		Sanctum::actingAs($admin);

		$this->getJson("/api/v1/users/{$this->tester->id}/departure-impact")->assertOk()
			->assertJsonCount(0, 'data.sole_holder_documents')
			->assertJsonPath('data.tests.open', 1)
			->assertJsonPath('data.tests.validated', 0);

		$this->postJson("/api/v1/users/{$this->tester->id}/deactivate")->assertOk();
		$this->assertSame($this->manager->id, Document::query()->findOrFail($id)->owner_id);
		$this->assertTrue(AuditEvent::query()->where('action', 'document.ownership_transferred')->exists());
		// La désactivation simple garde le trousseau : le compte peut être réactivé.
		$this->assertDatabaseHas('keyring_entries', ['document_id' => $id, 'user_id' => $this->tester->id]);

		$this->deleteJson("/api/v1/users/{$this->tester->id}")->assertNoContent();
		$this->assertDatabaseMissing('keyring_entries', ['document_id' => $id, 'user_id' => $this->tester->id]);
		$request = ReencryptionRequest::query()->sole();
		$this->assertSame('deleted', $request->reason->value);
		$this->assertSame($this->tester->id, $request->departed_user_id);

		Sanctum::actingAs($this->manager);
		$item = $this->getJson("/api/v1/tests/{$this->test->id}/reencryptions")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.document.id', $id)
			->assertJsonPath('data.0.reason', 'deleted')
			->assertJsonPath('meta.progress.0.total', 1)
			->json('data.0.id');
		$this->rekey((string) $item, [$this->manager]);

		$this->assertNotNull(ReencryptionItem::query()->findOrFail($item)->completed_at);
		$this->assertSame('done', $request->refresh()->status->value);
		$this->getJson("/api/v1/tests/{$this->test->id}/reencryptions")->assertJsonCount(0, 'data')->assertJsonCount(0, 'meta.progress');
	}

	/**
	 * Dernier détenteur : la liste « détenteur unique » le signale, la
	 * suppression exige une confirmation explicite et le document peut être
	 * purgé.
	 *
	 * @return void
	 */
	public function test_the_last_holder_needs_an_explicit_confirmation_and_can_be_purged(): void
	{
		$id = $this->testerDocument();
		// Seul le testeur détient la CEK (document antérieur au trousseau d'équipe).
		KeyringEntry::query()->where('document_id', $id)->where('user_id', $this->manager->id)->delete();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/sole-holder-documents")->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.id', $id)
			->assertJsonPath('data.0.holder', $this->tester->name);
		Sanctum::actingAs($this->tester);
		$this->getJson("/api/v1/tests/{$this->test->id}/sole-holder-documents")->assertForbidden();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}/departure-impact")->assertOk()
			->assertJsonPath('data.sole_holder_documents.0.id', $id);
		$this->deleteJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}")
			->assertUnprocessable()->assertJsonValidationErrors('confirm_last_holder', 'details');
		$this->assertDatabaseHas('test_members', ['test_id' => $this->test->id, 'user_id' => $this->tester->id]);

		$path = Document::query()->findOrFail($id)->storage_path;
		$this->deleteJson("/api/v1/documents/{$id}")->assertNoContent();
		$this->assertDatabaseMissing('documents', ['id' => $id]);
		$this->assertFalse(Document::disk()->exists($path));
		$this->assertTrue(AuditEvent::query()->where('action', 'document.purged')->exists());

		// Plus de document à détenteur unique : la désaffectation passe sans confirmation.
		$this->deleteJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}")->assertNoContent();
	}

	/**
	 * Désaffectation d'un test validé : révocation douce seule, aucune
	 * demande de rechiffrement, limite tracée.
	 *
	 * @return void
	 */
	public function test_leaving_a_validated_test_is_a_soft_revocation_only(): void
	{
		$id = $this->testerDocument();
		$this->test->forceFill(['status' => TestStatus::Validated])->save();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}/departure-impact")
			->assertJsonPath('data.tests.open', 0)
			->assertJsonPath('data.tests.validated', 1);
		$this->deleteJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}")->assertNoContent();

		$this->assertDatabaseMissing('keyring_entries', ['document_id' => $id, 'user_id' => $this->tester->id]);
		$this->assertSame(0, ReencryptionRequest::query()->count());
		$audit = AuditEvent::query()->where('action', 'document.reencryption_requested')->sole();
		$this->assertSame('soft', $audit->after['mode'] ?? null);
		$this->assertSame($this->manager->id, Document::query()->findOrFail($id)->owner_id);
	}

	/**
	 * Incident : révocation forte aussitôt, même sur un test validé.
	 *
	 * @return void
	 */
	public function test_an_incident_requests_a_strong_revocation_everywhere(): void
	{
		$this->testerDocument();
		$this->test->forceFill(['status' => TestStatus::Validated])->save();

		Sanctum::actingAs($this->admin());
		$this->postJson("/api/v1/users/{$this->tester->id}/deactivate", ['incident' => true])->assertOk();

		$this->assertSame(0, KeyringEntry::query()->where('user_id', $this->tester->id)->count());
		$this->assertSame('incident', ReencryptionRequest::query()->sole()->reason->value);
	}

	/**
	 * La demande va d'abord au propriétaire ; après une relance (24 h), tout
	 * détenteur la voit et peut la traiter.
	 *
	 * @return void
	 */
	public function test_a_request_goes_to_the_owner_first_then_to_every_holder(): void
	{
		$id = $this->testerDocument();
		$second = $this->member(TenantRole::Tester);
		$member = new TestMember(['user_id' => $second->id, 'role' => TenantRole::Tester]);
		$member->tenant_id = $this->client->id;
		$member->added_by = $this->manager->id;
		$this->test->members()->save($member);
		$entry = new KeyringEntry(['user_id' => $second->id, 'pkesk' => base64_encode('pkesk-second')]);
		$entry->tenant_id = $this->client->id;
		$entry->created_by = $this->tester->id;
		Document::query()->findOrFail($id)->keyring()->save($entry);

		// Le testeur propriétaire quitte l'équipe : la propriété passe au chef de projet.
		Sanctum::actingAs($this->manager);
		$this->deleteJson("/api/v1/tests/{$this->test->id}/members/{$this->tester->id}")->assertNoContent();

		Sanctum::actingAs($second);
		$this->getJson("/api/v1/tests/{$this->test->id}/reencryptions")->assertOk()
			->assertJsonCount(0, 'data')
			->assertJsonPath('meta.progress', null);

		$this->travel(25)->hours();
		$this->artisan('suivi:remind-reencryptions')->assertSuccessful();
		$this->assertSame(1, ReencryptionRequest::query()->sole()->reminders);

		$item = $this->getJson("/api/v1/tests/{$this->test->id}/reencryptions")->assertJsonCount(1, 'data')->json('data.0.id');
		$this->rekey((string) $item, [$this->manager, $second]);
		$this->assertSame('done', ReencryptionRequest::query()->sole()->status->value);
	}

	/**
	 * Une révocation forte dont le rechiffrement échoue reste en attente et se
	 * relance (suivi du sprint 7) ; un non-détenteur ne peut pas la traiter.
	 *
	 * @return void
	 */
	public function test_a_failed_strong_revocation_can_be_resumed(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));
		$client = $this->member(TenantRole::Client);
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/documents/{$id}/access", ['user_id' => $client->id])->assertCreated();
		$share = $this->getJson("/api/v1/tests/{$this->test->id}/share-requests")->json('data.0.id');
		$this->postJson("/api/v1/share-requests/{$share}/complete", ['entries' => [
			['document_id' => $id, 'pkesk' => base64_encode('pkesk-client')],
		]])->assertOk();

		$first = $this->postJson("/api/v1/documents/{$id}/revocations", ['user_id' => $client->id, 'mode' => 'strong'])
			->assertCreated()->json('data.replacement.id');
		// Le navigateur échoue : la session reste ouverte, rien n'est finalisé.
		$item = ReencryptionItem::query()->sole();
		$this->assertNull($item->completed_at);

		// Le testeur, propriétaire du document, voit la demande et la relance.
		Sanctum::actingAs($this->tester);
		$this->getJson("/api/v1/tests/{$this->test->id}/reencryptions")->assertJsonPath('data.0.reason', 'revocation');
		$this->rekey($item->id, [$this->manager, $this->tester]);
		$this->assertDatabaseMissing('documents', ['id' => $first]);
		$this->assertNotNull($item->refresh()->completed_at);

		Sanctum::actingAs($client);
		$this->postJson("/api/v1/reencryption-items/{$item->id}/replacement")->assertStatus(409);
	}

	/**
	 * Transfert manuel de propriété : vers un détenteur seulement, par le
	 * propriétaire ou la direction du test.
	 *
	 * @return void
	 */
	public function test_ownership_is_transferred_to_a_holder_only(): void
	{
		$id = $this->testerDocument();
		$client = $this->member(TenantRole::Client);

		Sanctum::actingAs($client);
		$this->postJson("/api/v1/documents/{$id}/owner", ['user_id' => $client->id])->assertForbidden();

		// Le panneau d'accès liste les détenteurs, cibles possibles du transfert.
		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/documents/{$id}/access")->assertOk()
			->assertJsonPath('data.owner_id', $this->tester->id)
			->assertJsonCount(2, 'data.holders');

		Sanctum::actingAs($this->tester);
		$this->postJson("/api/v1/documents/{$id}/owner", ['user_id' => $client->id])
			->assertUnprocessable()->assertJsonValidationErrors('user_id', 'details');
		$this->postJson("/api/v1/documents/{$id}/owner", ['user_id' => $this->manager->id])->assertOk()
			->assertJsonPath('data.owner_id', $this->manager->id);
		$this->assertSame($this->manager->id, Document::query()->findOrFail($id)->owner_id);
	}

	/**
	 * Retrait d'une organisation : rattachement et équipes retirés, mêmes
	 * règles limitées à l'organisation ; réservé à l'administrateur.
	 *
	 * @return void
	 */
	public function test_removing_a_tenant_member_applies_the_same_rules(): void
	{
		$id = $this->testerDocument();

		Sanctum::actingAs($this->manager);
		$this->deleteJson("/api/v1/tenants/{$this->client->id}/members/{$this->tester->id}")->assertForbidden();

		Sanctum::actingAs($this->admin());
		$this->getJson("/api/v1/tenants/{$this->client->id}/members/{$this->tester->id}/departure-impact")->assertOk()
			->assertJsonPath('data.tests.open', 1);
		$this->deleteJson("/api/v1/tenants/{$this->client->id}/members/{$this->tester->id}")->assertNoContent();

		$this->assertDatabaseMissing('test_members', ['test_id' => $this->test->id, 'user_id' => $this->tester->id]);
		$this->assertDatabaseMissing('tenant_user', ['tenant_id' => $this->client->id, 'user_id' => $this->tester->id]);
		$this->assertDatabaseMissing('keyring_entries', ['document_id' => $id, 'user_id' => $this->tester->id]);
		$this->assertSame('tenant_removed', ReencryptionRequest::query()->sole()->reason->value);
		$this->assertTrue(AuditEvent::query()->where('action', 'tenant.member_removed')->exists());
	}
}
