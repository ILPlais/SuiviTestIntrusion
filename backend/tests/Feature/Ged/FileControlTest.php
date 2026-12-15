<?php

namespace Tests\Feature\Ged;

use App\Enums\AuditAction;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Contrôle des fichiers de la GED (ged-chiffree-7, 13.08) : politique de dépôt
 * communiquée au navigateur, revérification serveur du type, de la taille et
 * de l'indicateur « exécutable », refus audités, exécutables acceptés par
 * l'organisation avec confirmation et étiquette.
 */
class FileControlTest extends TestCase
{
	use RefreshDatabase;
	use GedFixtures;

	/**
	 * La liste des documents porte la politique de dépôt : taille maximale,
	 * types acceptés et paramètre de l'organisation.
	 *
	 * @return void
	 */
	public function test_the_document_list_carries_the_upload_policy(): void
	{
		Sanctum::actingAs($this->tester);

		$this->getJson("/api/v1/tests/{$this->test->id}/documents")
			->assertOk()
			->assertJsonPath('meta.upload_policy.max_file_size', 100 * 1024 * 1024)
			->assertJsonPath('meta.upload_policy.allow_executables', false)
			->assertJsonPath('meta.upload_policy.allowed_types', config('suivi.ged.allowed_types'));
	}

	/**
	 * Un type hors liste, une taille excessive ou un exécutable sont refusés par
	 * le serveur, et chaque refus est audité.
	 *
	 * @return void
	 */
	public function test_the_server_refuses_and_audits_forbidden_files(): void
	{
		$blob = random_bytes(500);
		Sanctum::actingAs($this->tester);
		$url = "/api/v1/tests/{$this->test->id}/documents";

		$this->postJson($url, $this->payload($blob, ['mime' => 'text/html']))->assertUnprocessable()->assertJsonValidationErrors('mime', 'details');
		$this->postJson($url, $this->payload($blob, ['plain_size' => 100 * 1024 * 1024 + 1]))->assertUnprocessable()->assertJsonValidationErrors('plain_size', 'details');
		$this->postJson($url, $this->payload($blob, ['mime' => 'application/octet-stream', 'executable' => true, 'confirm_malicious' => true]))
			->assertUnprocessable()->assertJsonValidationErrors('executable', 'details');

		$this->assertSame(0, Document::query()->count());
		$reasons = AuditEvent::query()->where('action', AuditAction::DocumentRejected)->orderBy('id')->get()
			->map(fn (AuditEvent $event) => [$event->after['reason'] ?? null, $event->after['checked_by'] ?? null])->all();
		$this->assertSame([['type_not_allowed', 'server'], ['too_large', 'server'], ['executable', 'server']], $reasons);
	}

	/**
	 * Une organisation qui accepte les exécutables exige la confirmation de
	 * l'auteur ; le document porte alors l'étiquette, jusque dans l'audit.
	 *
	 * @return void
	 */
	public function test_an_allowing_organisation_labels_confirmed_executables(): void
	{
		$this->client->forceFill(['allow_executables' => true])->save();
		$blob = random_bytes(800);
		Sanctum::actingAs($this->tester);
		$url = "/api/v1/tests/{$this->test->id}/documents";
		$this->getJson($url)->assertJsonPath('meta.upload_policy.allow_executables', true);

		$executable = ['name' => 'charge.exe', 'mime' => 'application/octet-stream', 'executable' => true];
		$this->postJson($url, $this->payload($blob, $executable))->assertUnprocessable()->assertJsonValidationErrors('confirm_malicious', 'details');
		$this->assertFalse(AuditEvent::query()->where('action', AuditAction::DocumentRejected)->exists());

		$id = (string) $this->postJson($url, $this->payload($blob, $executable + ['confirm_malicious' => true]))
			->assertCreated()
			->assertJsonPath('data.potentially_malicious', true)
			->json('data.id');
		$this->sendPart($id, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk();

		$this->getJson($url)->assertJsonPath('data.0.potentially_malicious', true);
		$event = AuditEvent::query()->where('action', AuditAction::DocumentUploaded)->sole();
		$this->assertTrue($event->after['potentially_malicious'] ?? null);
	}

	/**
	 * Un dépôt ordinaire n'est pas étiqueté.
	 *
	 * @return void
	 */
	public function test_an_ordinary_document_is_not_labelled(): void
	{
		Sanctum::actingAs($this->tester);
		$id = $this->deposit(random_bytes(600));

		$this->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('data.potentially_malicious', false);
	}

	/**
	 * Le navigateur signale ses refus, audités sans contenu ; le client final,
	 * qui ne dépose pas, ne peut pas en signaler.
	 *
	 * @return void
	 */
	public function test_browser_rejections_are_audited(): void
	{
		Sanctum::actingAs($this->tester);
		$url = "/api/v1/tests/{$this->test->id}/documents/rejections";

		$this->postJson($url, ['name' => 'photo.png', 'size' => 1234, 'mime' => 'application/pdf', 'reason' => 'extension_mismatch'])->assertNoContent();
		$this->postJson($url, ['name' => 'x', 'size' => 1, 'reason' => 'autre'])->assertUnprocessable();

		$event = AuditEvent::query()->where('action', AuditAction::DocumentRejected)->sole();
		// assertEquals : une colonne JSON de MySQL réordonne les clés.
		$this->assertEquals(['name' => 'photo.png', 'size' => 1234, 'mime' => 'application/pdf', 'reason' => 'extension_mismatch', 'checked_by' => 'browser'], $event->after);
		$this->assertSame($this->tester->id, $event->user_id);

		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->postJson($url, ['name' => 'a.exe', 'size' => 1, 'reason' => 'executable'])->assertForbidden();
	}

	/**
	 * Seul l'administrateur d'instance change le paramètre de l'organisation ;
	 * le changement est audité.
	 *
	 * @return void
	 */
	public function test_only_an_instance_admin_allows_executables(): void
	{
		Sanctum::actingAs($this->manager);
		$this->patchJson("/api/v1/tenants/{$this->client->id}", ['allow_executables' => true])->assertForbidden();
		$this->patchJson("/api/v1/tenants/{$this->client->id}", ['name' => 'Client renommé'])->assertOk()->assertJsonPath('data.allow_executables', false);

		Sanctum::actingAs(User::factory()->create(['is_instance_admin' => true]));
		$this->patchJson("/api/v1/tenants/{$this->client->id}", ['allow_executables' => true])->assertOk()->assertJsonPath('data.allow_executables', true);

		$event = AuditEvent::query()->where('action', AuditAction::TenantUpdated)->latest('id')->firstOrFail();
		$this->assertSame(['allow_executables' => true], $event->after);
		$this->assertTrue($this->client->fresh()?->allow_executables);
	}
}
