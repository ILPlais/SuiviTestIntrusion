<?php

namespace Tests\Feature\Ged;

use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

/**
 * Préparatifs communs aux tests de la GED (ged-chiffree-3 et suivants) :
 * organisation cliente, équipe du test (chef de projet auteur et testeur
 * affecté, dotés de clés), disque « ged » factice et dépôt par l'API.
 */
trait GedFixtures
{
	/**
	 * Organisation cliente.
	 *
	 * @var Tenant
	 */
	protected Tenant $client;

	/**
	 * Chef de projet, auteur du test.
	 *
	 * @var User
	 */
	protected User $manager;

	/**
	 * Testeur affecté au test.
	 *
	 * @var User
	 */
	protected User $tester;

	/**
	 * Test de l'organisation, équipe : chef de projet et testeur.
	 *
	 * @var PenetrationTest
	 */
	protected PenetrationTest $test;

	/**
	 * Crée l'organisation, l'équipe et le test ; disques « ged » et
	 * d'assemblage factices.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();
		Storage::fake('ged');
		Storage::fake('ged_staging');

		$this->client = Tenant::factory()->create();
		$this->manager = $this->member(TenantRole::ProjectManager);
		$this->tester = $this->member(TenantRole::Tester);
		$this->test = $this->openTest('PT-1');
		$member = new TestMember(['user_id' => $this->tester->id, 'role' => TenantRole::Tester]);
		$member->tenant_id = $this->client->id;
		$member->added_by = $this->manager->id;
		$this->test->members()->save($member);
	}

	/**
	 * Crée un membre de l'organisation avec une clé publique factice.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @return User
	 */
	protected function member(TenantRole $role): User
	{
		$user = User::factory()->create();
		$user->forceFill([
			'public_key' => "-----BEGIN PGP PUBLIC KEY BLOCK-----\n{$user->id}\n-----END PGP PUBLIC KEY BLOCK-----",
			'key_fingerprint' => hash('sha256', (string) $user->id),
		])->save();
		$user->tenants()->attach($this->client->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Ouvre un test au nom du chef de projet (qui entre dans l'équipe).
	 *
	 * @param string $reference Référence du test.
	 * @return PenetrationTest
	 */
	protected function openTest(string $reference): PenetrationTest
	{
		Sanctum::actingAs($this->manager);
		$id = $this->postJson('/api/v1/tests', [
			'tenant_id' => $this->client->id,
			'reference' => $reference,
			'title' => 'Test interne',
			'type' => 'grey_box',
			'exposure' => 'internal',
		])->assertCreated()->json('data.id');

		return PenetrationTest::query()->findOrFail($id);
	}

	/**
	 * Métadonnées d'ouverture valides pour un blob donné.
	 *
	 * @param string $blob Blob « chiffré » simulé.
	 * @param array<string, mixed> $overrides Champs à remplacer.
	 * @return array<string, mixed>
	 */
	protected function payload(string $blob, array $overrides = []): array
	{
		return array_merge([
			'name' => 'capture écran.png',
			'mime' => 'image/png',
			'plain_size' => strlen($blob) - 100,
			'schema_crypto' => 'openpgp-v6/seipd2-aes256-gcm',
			'links' => [['type' => 'test', 'id' => $this->test->id]],
		], $overrides);
	}

	/**
	 * Données de finalisation valides pour un blob donné : taille, hash et
	 * trousseau de l'équipe (chef de projet et testeur).
	 *
	 * @param string $blob Blob « chiffré » simulé.
	 * @param array<string, mixed> $overrides Champs à remplacer.
	 * @return array<string, mixed>
	 */
	protected function completion(string $blob, array $overrides = []): array
	{
		return array_merge([
			'cipher_size' => strlen($blob),
			'cipher_hash' => hash('sha256', $blob),
			'keyring' => [
				['user_id' => $this->manager->id, 'pkesk' => base64_encode('pkesk-chef')],
				['user_id' => $this->tester->id, 'pkesk' => base64_encode('pkesk-testeur')],
			],
		], $overrides);
	}

	/**
	 * Ouvre une session de téléversement et rend l'identifiant du document.
	 *
	 * @param string $blob Blob « chiffré » simulé.
	 * @return string
	 */
	protected function open(string $blob): string
	{
		return (string) $this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob))->assertCreated()->json('data.id');
	}

	/**
	 * Envoie une partie du blob.
	 *
	 * @param string $documentId Document en cours de dépôt.
	 * @param int $number Numéro de la partie.
	 * @param string $bytes Octets de la partie.
	 * @return TestResponse<Response>
	 */
	protected function sendPart(string $documentId, int $number, string $bytes): TestResponse
	{
		return $this->post("/api/v1/documents/{$documentId}/parts/{$number}", [
			'part' => UploadedFile::fake()->createWithContent('partie.bin', $bytes),
		], ['Accept' => 'application/json']);
	}

	/**
	 * Dépose un blob complet (une partie) et rend l'identifiant du document prêt.
	 *
	 * @param string $blob Blob « chiffré » simulé.
	 * @return string
	 */
	protected function deposit(string $blob): string
	{
		$id = $this->open($blob);
		$this->sendPart($id, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk();

		return $id;
	}
}
