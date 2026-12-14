<?php

namespace Tests\Feature\Ged;

use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\KeyringEntry;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use App\Models\Vulnerability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Dépôt d'une preuve chiffrée (ged-chiffree-3, 11.11, 13.01, 13.05) : session
 * de téléversement, parties dans l'ordre, finalisation sur la taille et le
 * hash du blob, trousseau limité à l'équipe du test, liens vers des objets du
 * test, chemin sans nom d'origine, classe Écriture lourde, purge des dépôts
 * abandonnés.
 */
class DocumentUploadTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Chef de projet, auteur du test.
	 *
	 * @var User
	 */
	private User $manager;

	/**
	 * Testeur affecté au test.
	 *
	 * @var User
	 */
	private User $tester;

	/**
	 * Test de l'organisation, équipe : chef de projet et testeur.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Crée l'organisation, l'équipe et le test ; disque « ged » factice.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();
		Storage::fake('ged');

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
	private function member(TenantRole $role): User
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
	private function openTest(string $reference): PenetrationTest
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
	private function payload(string $blob, array $overrides = []): array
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
	private function completion(string $blob, array $overrides = []): array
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
	private function open(string $blob): string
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
	private function sendPart(string $documentId, int $number, string $bytes): TestResponse
	{
		return $this->post("/api/v1/documents/{$documentId}/parts/{$number}", [
			'part' => UploadedFile::fake()->createWithContent('partie.bin', $bytes),
		], ['Accept' => 'application/json']);
	}

	/**
	 * Un testeur de l'équipe dépose une preuve en deux parties ; elle devient
	 * visible une fois le hash vérifié, et le dépôt est audité.
	 *
	 * @return void
	 */
	public function test_a_team_member_uploads_an_encrypted_evidence_in_parts(): void
	{
		$blob = random_bytes(3000);
		Sanctum::actingAs($this->tester);

		$id = $this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob))
			->assertCreated()
			->assertJsonPath('data.status', 'uploading')
			->assertJsonPath('data.part_size', 16 * 1024 * 1024)
			->json('data.id');

		// Invisible tant que le dépôt n'est pas finalisé.
		$this->getJson("/api/v1/tests/{$this->test->id}/documents")->assertOk()->assertJsonCount(0, 'data');

		$this->sendPart($id, 0, substr($blob, 0, 2000))->assertOk()->assertJsonPath('data.received_size', 2000);
		$this->sendPart($id, 1, substr($blob, 2000))->assertOk()->assertJsonPath('data.parts_received', 2);
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk()->assertJsonPath('data.status', 'ready');

		$document = Document::query()->findOrFail($id);
		$this->assertSame(DocumentStatus::Ready, $document->status);
		$this->assertSame($this->tester->id, $document->owner_id);
		// Chemin {tenant}/{test}/{yyyy}/{mm}/{id}.bin, sans le nom d'origine (11.11).
		$expected = sprintf('%s/%s/%s/%s.bin', strtolower($this->client->id), strtolower($this->test->id), now()->format('Y/m'), strtolower($id));
		$this->assertSame($expected, $document->storage_path);
		$this->assertSame($blob, Storage::disk('ged')->get($document->storage_path));

		$this->getJson("/api/v1/tests/{$this->test->id}/documents")
			->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.name', 'capture écran.png')
			->assertJsonPath('data.0.has_key', true)
			->assertJsonPath('data.0.links.0.type', 'test');

		$event = AuditEvent::query()->where('action', AuditAction::DocumentUploaded)->sole();
		$keyring = [$this->manager->id, $this->tester->id];
		sort($keyring);
		$this->assertEquals($keyring, $event->after['keyring'] ?? null);
	}

	/**
	 * Un blob dont le hash ne correspond pas est refusé à la finalisation, et le
	 * dépôt disparaît.
	 *
	 * @return void
	 */
	public function test_a_blob_with_another_hash_is_refused_and_discarded(): void
	{
		$blob = random_bytes(1000);
		Sanctum::actingAs($this->tester);
		$id = $this->open($blob);

		$altered = $blob;
		$altered[10] = chr(ord($altered[10]) ^ 1);
		$this->sendPart($id, 0, $altered)->assertOk();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertUnprocessable()->assertJsonValidationErrors('cipher_hash', 'details');

		$this->assertNull(Document::query()->find($id));
		$this->assertSame([], Storage::disk('ged')->allFiles());
	}

	/**
	 * Le trousseau doit couvrir exactement l'équipe : un membre oublié ou le
	 * client final ajouté sont refusés.
	 *
	 * @return void
	 */
	public function test_the_keyring_must_match_the_team(): void
	{
		$client = $this->member(TenantRole::Client);
		$blob = random_bytes(500);
		Sanctum::actingAs($this->tester);
		$id = $this->open($blob);
		$this->sendPart($id, 0, $blob)->assertOk();

		$missing = $this->completion($blob, ['keyring' => [['user_id' => $this->tester->id, 'pkesk' => base64_encode('x')]]]);
		$this->postJson("/api/v1/documents/{$id}/complete", $missing)->assertUnprocessable()->assertJsonValidationErrors('keyring', 'details');

		$withClient = $this->completion($blob);
		$withClient['keyring'][] = ['user_id' => $client->id, 'pkesk' => base64_encode('y')];
		$this->postJson("/api/v1/documents/{$id}/complete", $withClient)->assertUnprocessable()->assertJsonValidationErrors('keyring', 'details');

		$this->assertSame(DocumentStatus::Uploading, Document::query()->findOrFail($id)->status);
		$this->assertSame(0, KeyringEntry::query()->count());
	}

	/**
	 * Seuls les membres de l'équipe déposent ; le client final, ou un testeur non
	 * affecté, sont refusés.
	 *
	 * @return void
	 */
	public function test_only_team_members_upload(): void
	{
		$blob = random_bytes(500);
		foreach ([$this->member(TenantRole::Client), $this->member(TenantRole::Tester)] as $outsider) {
			Sanctum::actingAs($outsider);
			$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob))->assertForbidden();
		}
		$this->assertSame(0, Document::query()->count());
	}

	/**
	 * Les liens visent des objets du même test : une vulnérabilité d'un autre
	 * test est refusée ; une vulnérabilité et une phase du test sont acceptées.
	 *
	 * @return void
	 */
	public function test_links_must_target_objects_of_the_test(): void
	{
		$foreign = $this->vulnerability($this->openTest('PT-2'));
		$own = $this->vulnerability($this->test);
		$blob = random_bytes(500);
		Sanctum::actingAs($this->tester);

		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob, ['links' => [['type' => 'vulnerability', 'id' => $foreign->id]]]))
			->assertUnprocessable()->assertJsonValidationErrors('links', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob, ['links' => [
			['type' => 'vulnerability', 'id' => $own->id],
			['type' => 'phase', 'id' => $own->phase_id],
		]]))->assertCreated()->assertJsonCount(2, 'data.links');
	}

	/**
	 * Parties hors d'ordre, au-delà de la taille annoncée, ou envoyées par un
	 * autre compte : refusées.
	 *
	 * @return void
	 */
	public function test_parts_are_sequential_bounded_and_owned(): void
	{
		$blob = random_bytes(1000);
		Sanctum::actingAs($this->tester);
		$id = $this->open($blob);

		$this->sendPart($id, 1, 'x')->assertStatus(409);
		// Au-delà du surcoût maximal du chiffrement pour 900 octets de clair.
		$this->sendPart($id, 0, random_bytes(900 + 32 + 4096 + 1))->assertUnprocessable()->assertJsonValidationErrors('part', 'details');

		Sanctum::actingAs($this->manager);
		$this->sendPart($id, 0, $blob)->assertForbidden();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertForbidden();
	}

	/**
	 * Taille annoncée incohérente ou au-delà du maximum : refusée.
	 *
	 * @return void
	 */
	public function test_sizes_are_checked(): void
	{
		$blob = random_bytes(500);
		Sanctum::actingAs($this->tester);

		$id = $this->open($blob);
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob, ['cipher_size' => 10 * 1024 * 1024]))
			->assertUnprocessable()->assertJsonValidationErrors('cipher_size', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob, ['plain_size' => 100 * 1024 * 1024 + 1]))
			->assertUnprocessable()->assertJsonValidationErrors('plain_size', 'details');
	}

	/**
	 * L'auteur abandonne son dépôt ; la purge efface les dépôts inachevés depuis
	 * plus de 24 heures, blob partiel compris, et garde les autres.
	 *
	 * @return void
	 */
	public function test_abandoned_uploads_are_aborted_or_purged(): void
	{
		$blob = random_bytes(1000);
		Sanctum::actingAs($this->tester);
		$aborted = $this->open($blob);
		$this->sendPart($aborted, 0, substr($blob, 0, 100))->assertOk();
		$this->deleteJson("/api/v1/documents/{$aborted}/upload")->assertNoContent();
		$this->assertNull(Document::query()->find($aborted));

		$stale = $this->open($blob);
		$this->sendPart($stale, 0, substr($blob, 0, 100))->assertOk();
		$recent = $this->open($blob);
		Document::query()->whereKey($stale)->update(['created_at' => now()->subHours(25)]);

		Artisan::call('suivi:purge-uploads');

		$this->assertNull(Document::query()->find($stale));
		$this->assertNotNull(Document::query()->find($recent));
		$this->assertSame([], Storage::disk('ged')->allFiles());
	}

	/**
	 * L'ouverture et la finalisation relèvent de la classe Écriture lourde ; les
	 * parties passent une à une.
	 *
	 * @return void
	 */
	public function test_heavy_write_rate_limiting_applies(): void
	{
		$middleware = fn (string $name): array => Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [];

		$this->assertContains('throttle:heavy', $middleware('v1.tests.documents.store'));
		$this->assertContains('throttle:heavy', $middleware('v1.documents.complete'));
		$this->assertContains('concurrent:heavy', $middleware('v1.documents.parts'));
	}

	/**
	 * Crée une vulnérabilité dans la première phase d'un test.
	 *
	 * @param PenetrationTest $test Test visé.
	 * @return Vulnerability
	 */
	private function vulnerability(PenetrationTest $test): Vulnerability
	{
		$phase = $test->phases()->orderBy('position')->firstOrFail();

		return Vulnerability::record($test, ['title' => 'Constat', 'phase_id' => $phase->id], null, null, $this->manager);
	}
}
