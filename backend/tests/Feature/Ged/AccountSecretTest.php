<?php

namespace Tests\Feature\Ged;

use App\Models\DocumentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Secret d'un compte de test du périmètre (engagement-7, 11.07, 13.01) : un
 * document de la GED, chiffré dans le navigateur, lié au compte ; le serveur ne
 * voit jamais le clair. Seuls les comptes portent un secret, et la suppression
 * du compte laisse le secret dans la GED, rattaché au test.
 */
class AccountSecretTest extends TestCase
{
	use RefreshDatabase;
	use GedFixtures;

	/**
	 * Déclare un objet du périmètre par l'API et renvoie son identifiant.
	 *
	 * @param array<string, mixed> $fields Type et champs de l'objet.
	 * @param string|null $testId Test visé ; par défaut, le test de l'équipe.
	 * @return string
	 */
	private function scopeObject(array $fields, ?string $testId = null): string
	{
		return (string) $this->postJson('/api/v1/tests/'.($testId ?? $this->test->id).'/scope-objects', $fields)->assertCreated()->json('data.id');
	}

	/**
	 * Dépose un secret (blob complet) lié aux objets donnés.
	 *
	 * @param list<array{type: string, id: string}> $links Liens du document.
	 * @return string
	 */
	private function depositSecret(array $links): string
	{
		$blob = random_bytes(400);
		$id = (string) $this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob, [
			'name' => 'secret-admin.txt',
			'mime' => 'text/plain',
			'links' => $links,
		]))->assertCreated()->json('data.id');
		$this->sendPart($id, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk();

		return $id;
	}

	/**
	 * Le secret se lie à un compte du test ; une machine ou le compte d'un autre
	 * test sont refusés avec le message des liens étrangers.
	 *
	 * @return void
	 */
	public function test_a_secret_is_linked_to_an_account_of_the_test_only(): void
	{
		Sanctum::actingAs($this->tester);
		$this->getJson("/api/v1/tests/{$this->test->id}")->assertOk()->assertJsonPath('data.can_upload_documents', true);
		$account = $this->scopeObject(['type' => 'account', 'username' => 'admin', 'role_description' => 'Administrateur']);
		$host = $this->scopeObject(['type' => 'host', 'address' => '203.0.113.10']);
		$other = $this->openTest('PT-2');
		Sanctum::actingAs($this->manager);
		$foreignAccount = $this->scopeObject(['type' => 'account', 'username' => 'autre'], $other->id);
		Sanctum::actingAs($this->tester);

		$id = $this->depositSecret([['type' => 'scope_object', 'id' => $account]]);
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")
			->assertOk()
			->assertJsonPath('data.0.id', $id)
			->assertJsonPath('data.0.links.0', ['type' => 'scope_object', 'id' => $account]);

		foreach ([$host, $foreignAccount] as $target) {
			$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload(random_bytes(400), [
				'links' => [['type' => 'scope_object', 'id' => $target]],
			]))->assertUnprocessable()->assertJsonValidationErrors('links', 'details');
		}
	}

	/**
	 * Supprimer le compte laisse son secret dans la GED, rattaché au test ; un
	 * secret déjà rattaché au test perd seulement son lien vers le compte.
	 *
	 * @return void
	 */
	public function test_deleting_an_account_relinks_its_secret_to_the_test(): void
	{
		Sanctum::actingAs($this->tester);
		$account = $this->scopeObject(['type' => 'account', 'username' => 'admin']);
		$alone = $this->depositSecret([['type' => 'scope_object', 'id' => $account]]);
		$both = $this->depositSecret([['type' => 'scope_object', 'id' => $account], ['type' => 'test', 'id' => $this->test->id]]);

		$this->deleteJson("/api/v1/scope-objects/{$account}")->assertNoContent();

		foreach ([$alone, $both] as $document) {
			$links = DocumentLink::query()->where('document_id', $document)->get(['linkable_type', 'linkable_id'])->toArray();
			$this->assertSame([['linkable_type' => 'test', 'linkable_id' => $this->test->id]], $links);
		}
	}
}
