<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Lecture d'une preuve chiffrée (ged-chiffree-4, 11.11, 13.04) : fiche avec
 * l'entrée de trousseau du seul utilisateur courant, blob chiffré servi en
 * octets opaques ; rien pour un document en cours de dépôt ni pour un compte
 * hors de l'équipe.
 */
class DocumentReadTest extends TestCase
{
	use GedFixtures;
	use RefreshDatabase;

	/**
	 * Un membre lit la fiche avec sa propre entrée de trousseau, puis le blob,
	 * servi en application/octet-stream et en pièce jointe.
	 *
	 * @return void
	 */
	public function test_a_team_member_reads_the_document_and_its_blob(): void
	{
		$blob = random_bytes(2048);
		Sanctum::actingAs($this->tester);
		$id = $this->deposit($blob);

		$this->getJson("/api/v1/documents/{$id}")
			->assertOk()
			->assertJsonPath('data.pkesk', base64_encode('pkesk-testeur'))
			->assertJsonPath('data.cipher_hash', hash('sha256', $blob))
			->assertJsonPath('data.has_key', true);

		$response = $this->get("/api/v1/documents/{$id}/blob");
		$response->assertOk()
			->assertHeader('Content-Type', 'application/octet-stream')
			->assertHeader('Content-Length', '2048');
		$this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
		$this->assertStringNotContainsString('capture', (string) $response->headers->get('Content-Disposition'));
		$this->assertSame($blob, $response->streamedContent());

		// Chacun ne reçoit que sa propre entrée.
		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('data.pkesk', base64_encode('pkesk-chef'));
	}

	/**
	 * Un document en cours de dépôt n'est pas lisible, même par son auteur.
	 *
	 * @return void
	 */
	public function test_an_unfinished_upload_is_not_readable(): void
	{
		$blob = random_bytes(512);
		Sanctum::actingAs($this->tester);
		$id = $this->open($blob);
		$this->sendPart($id, 0, $blob)->assertOk();

		$this->getJson("/api/v1/documents/{$id}")->assertForbidden();
		$this->get("/api/v1/documents/{$id}/blob", ['Accept' => 'application/json'])->assertForbidden();
	}

	/**
	 * Le client final et un testeur hors de l'équipe n'ont ni la fiche ni le blob.
	 *
	 * @return void
	 */
	public function test_outsiders_cannot_read(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(512));

		foreach ([$this->member(TenantRole::Client), $this->member(TenantRole::Tester)] as $outsider) {
			Sanctum::actingAs($outsider);
			$this->getJson("/api/v1/documents/{$id}")->assertForbidden();
			$this->get("/api/v1/documents/{$id}/blob", ['Accept' => 'application/json'])->assertForbidden();
		}
	}
}
