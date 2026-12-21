<?php

namespace Tests\Feature\Progress;

use App\Enums\AuditAction;
use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Ged\GedFixtures;
use Tests\TestCase;

/**
 * Import Nmap XML (deroulement-7, 11.08 « Nmap XML ») côté serveur : le fichier
 * est analysé dans le navigateur ; l'API borne sa taille et reçoit les machines
 * exclues touchées par le balayage, qu'elle signale au chef de projet par un
 * commentaire du fil du test et une entrée du journal d'audit.
 */
class NmapImportTest extends TestCase
{
	use RefreshDatabase;
	use GedFixtures;

	/**
	 * Déclare une exécution de Nmap.
	 *
	 * @param array<string, mixed> $fields Champs ajoutés.
	 * @return string Identifiant de l'exécution.
	 */
	private function execution(array $fields = []): string
	{
		$tools = $this->getJson("/api/v1/tests/{$this->test->id}/tools")->collect('data');
		$phase = $this->getJson("/api/v1/tests/{$this->test->id}/phases")->collect('data')->firstWhere('code', PhaseCode::Reconnaissance->value)['id'];

		return (string) $this->postJson("/api/v1/tests/{$this->test->id}/executions", [
			'tool_id' => $tools->firstWhere('name', 'Nmap')['id'],
			'phase_id' => $phase,
			'started_at' => '2026-12-21T09:00:00Z',
			...$fields,
		])->assertCreated()->json('data.id');
	}

	/**
	 * La taille maximale d'un import est publiée avec le catalogue ; une
	 * machine exclue touchée est signalée au chef de projet, mentionné dans le
	 * fil du test, et journalisée ; seule une machine exclue du test peut l'être,
	 * pour une exécution importée.
	 *
	 * @return void
	 */
	public function test_an_excluded_target_hit_by_an_import_is_reported_to_the_project_manager(): void
	{
		Sanctum::actingAs($this->tester);
		$this->getJson("/api/v1/tests/{$this->test->id}/tools")->assertOk()->assertJsonPath('meta.import_max_size', 20 * 1024 * 1024);
		$excluded = (string) $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'host', 'address' => '203.0.113.66', 'included' => false])
			->assertCreated()->json('data.id');
		$included = (string) $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'host', 'address' => '203.0.113.10'])
			->assertCreated()->json('data.id');
		$import = $this->execution(['origin' => 'import', 'import_format' => 'nmap_xml', 'import_name' => 'scan.xml', 'scope_object_ids' => [$excluded, $included]]);
		$entry = $this->execution();

		$this->postJson("/api/v1/executions/{$import}/excluded-targets", ['scope_object_ids' => [$included]])
			->assertUnprocessable()->assertJsonValidationErrors('scope_object_ids', 'details');
		$this->postJson("/api/v1/executions/{$entry}/excluded-targets", ['scope_object_ids' => [$excluded]])->assertConflict();
		$this->postJson("/api/v1/executions/{$import}/excluded-targets", ['scope_object_ids' => [$excluded]])
			->assertCreated()->assertJsonPath('data.targets', 1)->assertJsonPath('data.notified', 1);

		$comment = $this->getJson("/api/v1/tests/{$this->test->id}/comments")->assertOk()->json('data.0');
		$this->assertStringContainsString('X-001 (Nmap)', $comment['body']);
		$this->assertStringContainsString('203.0.113.66', $comment['body']);
		$this->assertStringNotContainsString('203.0.113.10', $comment['body']);
		$this->assertSame([$this->manager->id], array_column($comment['mentions'], 'id'));
		$this->assertTrue(AuditEvent::query()->where('action', AuditAction::ExcludedTargetScanned->value)->exists());
		// Un seul signalement par import.
		$this->postJson("/api/v1/executions/{$import}/excluded-targets", ['scope_object_ids' => [$excluded]])->assertConflict();
		// Une machine exclue qui n'est pas une cible de l'exécution est refusée.
		$other = $this->execution(['origin' => 'import', 'import_format' => 'nmap_xml', 'import_name' => 'b.xml', 'scope_object_ids' => [$included]]);
		$this->postJson("/api/v1/executions/{$other}/excluded-targets", ['scope_object_ids' => [$excluded]])->assertUnprocessable();

		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->postJson("/api/v1/executions/{$import}/excluded-targets", ['scope_object_ids' => [$excluded]])->assertForbidden();
	}
}
