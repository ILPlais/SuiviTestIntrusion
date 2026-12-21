<?php

namespace Tests\Feature\Progress;

use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phases et tâches d'un test (deroulement-1, 11.08) : cinq phases par défaut,
 * désactivables et extensibles par le chef de projet ; tâches numérotées T-001
 * sans réattribution, six statuts et leurs transitions, motif d'un blocage ou
 * d'un abandon, résultat obligatoire pour terminer (« Vulnérable » exige une
 * vulnérabilité liée), vérification et réouverture d'une tâche vérifiée
 * réservées au chef de projet, liens vers les objectifs, les objets du
 * périmètre et les vulnérabilités du même test ; 404 hors organisation.
 */
class PhasesTasksTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente du test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Test d'intrusion de l'organisation cliente, avec ses cinq phases.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Chef de projet de l'organisation cliente.
	 *
	 * @var User
	 */
	private User $manager;

	/**
	 * Testeur de l'organisation cliente.
	 *
	 * @var User
	 */
	private User $tester;

	/**
	 * Crée l'organisation, son chef de projet, un testeur et un test avec ses phases.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
		$this->manager = $this->member(TenantRole::ProjectManager);
		$this->tester = $this->member(TenantRole::Tester);
		$this->test = $this->existingTest($this->client);
	}

	/**
	 * Crée un membre d'une organisation avec un rôle.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @param Tenant|null $tenant Organisation ; par défaut, l'organisation cliente.
	 * @return User
	 */
	private function member(TenantRole $role, ?Tenant $tenant = null): User
	{
		$user = User::factory()->create();
		$user->tenants()->attach(($tenant ?? $this->client)->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Crée un test et ses cinq phases dans une organisation, sans passer par l'API.
	 *
	 * @param Tenant $tenant Organisation du test.
	 * @return PenetrationTest
	 */
	private function existingTest(Tenant $tenant): PenetrationTest
	{
		return PenetrationTest::withoutTenantRestriction(function () use ($tenant): PenetrationTest {
			$test = PenetrationTest::factory()->create(['tenant_id' => $tenant->id]);
			foreach (PhaseCode::defaults() as $position => $code) {
				$phase = new Phase(['code' => $code, 'position' => $position + 1]);
				$phase->tenant_id = $tenant->id;
				$test->phases()->save($phase);
			}

			return $test;
		});
	}

	/**
	 * Identifiant d'une phase d'un test.
	 *
	 * @param PhaseCode $code Code de la phase.
	 * @param PenetrationTest|null $test Test ; par défaut, celui de l'organisation cliente.
	 * @return string
	 */
	private function phaseId(PhaseCode $code, ?PenetrationTest $test = null): string
	{
		return PenetrationTest::withoutTenantRestriction(
			fn () => (string) Phase::query()->where('test_id', ($test ?? $this->test)->id)->where('code', $code->value)->value('id'),
		);
	}

	/**
	 * Déclare une tâche dans la phase d'exploitation, au nom de l'utilisateur courant.
	 *
	 * @param array<string, mixed> $fields Champs ajoutés ou remplacés.
	 * @return string Identifiant de la tâche.
	 */
	private function task(array $fields = []): string
	{
		return (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", [
			'title' => 'Injection SQL sur /api/accounts',
			'phase_id' => $this->phaseId(PhaseCode::Exploitation),
			...$fields,
		])->assertCreated()->json('data.id');
	}

	/**
	 * Déclare une vulnérabilité dans la phase d'exploitation.
	 *
	 * @param PenetrationTest|null $test Test ; par défaut, celui de l'organisation cliente.
	 * @return string Identifiant de la vulnérabilité.
	 */
	private function vulnerability(?PenetrationTest $test = null): string
	{
		$test ??= $this->test;

		return (string) $this->postJson("/api/v1/tests/{$test->id}/vulnerabilities", [
			'title' => 'Exécution de code à distance',
			'phase_id' => $this->phaseId(PhaseCode::Exploitation, $test),
		])->assertCreated()->json('data.id');
	}

	/**
	 * Fait passer une tâche à un statut.
	 *
	 * @param string $task Identifiant de la tâche.
	 * @param array<string, mixed> $fields Statut visé, motif, résultat.
	 * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse>
	 */
	private function move(string $task, array $fields): \Illuminate\Testing\TestResponse
	{
		return $this->postJson("/api/v1/tasks/{$task}/status", $fields);
	}

	/**
	 * Le chef de projet ajoute une phase, la renomme et désactive une phase par
	 * défaut ; le nom d'une phase par défaut ne change pas, une phase qui
	 * contient des tâches reste active, un testeur ne découpe pas le test.
	 *
	 * @return void
	 */
	public function test_the_project_manager_extends_and_disables_phases(): void
	{
		Sanctum::actingAs($this->tester);
		$this->postJson("/api/v1/tests/{$this->test->id}/phases", ['name' => 'Rapport'])->assertForbidden();
		$this->task();
		$this->getJson("/api/v1/tests/{$this->test->id}/phases")
			->assertOk()
			->assertJsonCount(5, 'data')
			->assertJsonPath('data.2.code', 'exploitation')
			->assertJsonPath('data.2.task_count', 1)
			->assertJsonPath('data.2.closed_task_count', 0)
			->assertJsonPath('data.2.can_manage', false);

		Sanctum::actingAs($this->manager);
		$custom = $this->postJson("/api/v1/tests/{$this->test->id}/phases", ['name' => ' Rapport '])
			->assertCreated()
			->assertJsonPath('data.code', 'custom')
			->assertJsonPath('data.name', 'Rapport')
			->assertJsonPath('data.position', 6)
			->assertJsonPath('data.active', true)
			->json('data.id');
		$this->patchJson("/api/v1/phases/{$custom}", ['name' => 'Rédaction du rapport'])
			->assertOk()
			->assertJsonPath('data.name', 'Rédaction du rapport');

		$cleanup = $this->phaseId(PhaseCode::Cleanup);
		$this->patchJson("/api/v1/phases/{$cleanup}", ['name' => 'Ménage'])->assertJsonValidationErrors('name', 'details');
		$this->patchJson("/api/v1/phases/{$cleanup}", ['active' => false])
			->assertOk()
			->assertJsonPath('data.active', false);
		foreach ([false, 0, '0'] as $inactive) {
			$this->patchJson('/api/v1/phases/'.$this->phaseId(PhaseCode::Exploitation), ['active' => $inactive])
				->assertJsonValidationErrors('active', 'details');
		}

		// Ni tâche ni vulnérabilité dans une phase désactivée.
		$this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Retirer le webshell', 'phase_id' => $cleanup])
			->assertJsonValidationErrors('phase_id', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/vulnerabilities", ['title' => 'Constat', 'phase_id' => $cleanup])
			->assertJsonValidationErrors('phase_id', 'details');

		$this->getJson("/api/v1/tests/{$this->test->id}")
			->assertJsonPath('data.phases.4.active', false)
			->assertJsonPath('data.phases.5.name', 'Rédaction du rapport');

		$foreign = Tenant::factory()->create();
		Sanctum::actingAs($this->member(TenantRole::ProjectManager, $foreign));
		$this->getJson("/api/v1/tests/{$this->test->id}/phases")->assertNotFound();
		$this->patchJson("/api/v1/phases/{$custom}", ['active' => false])->assertNotFound();
	}

	/**
	 * Un testeur déclare des tâches numérotées T-001, T-002… avec leurs liens ;
	 * un numéro supprimé n'est jamais réattribué ; un lien vers un autre test
	 * est refusé ; seul le chef de projet supprime une tâche.
	 *
	 * @return void
	 */
	public function test_tasks_are_numbered_and_linked_to_entities_of_the_test(): void
	{
		Sanctum::actingAs($this->tester);
		$objective = $this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Prendre la main sur le site vitrine'])->json('data.id');
		$host = $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'host', 'address' => '203.0.113.10', 'hostname' => 'srv-api01'])
			->assertCreated()->json('data.id');
		$vulnerability = $this->vulnerability();

		$first = $this->postJson("/api/v1/tests/{$this->test->id}/tasks", [
			'title' => 'Injection SQL sur /api/accounts',
			'description' => 'Paramètres de tri et de filtre.',
			'phase_id' => $this->phaseId(PhaseCode::Exploitation),
			'planned_start' => '2026-12-02T13:00:00Z',
			'planned_end' => '2026-12-03T17:00:00Z',
			'objective_ids' => [$objective],
			'scope_object_ids' => [$host],
			'vulnerability_ids' => [$vulnerability],
		])->assertCreated()
			->assertJsonPath('data.reference', 'T-001')
			->assertJsonPath('data.status', 'todo')
			->assertJsonPath('data.result', null)
			->assertJsonPath('data.planned_start', '2026-12-02T13:00:00Z')
			->assertJsonPath('data.objectives.0.reference', 'O-1')
			->assertJsonPath('data.scope_objects.0.label', 'srv-api01')
			->assertJsonPath('data.vulnerabilities.0.id', $vulnerability)
			->assertJsonPath('data.assignees', [])
			->assertJsonPath('data.can_manage', true)
			->assertJsonPath('data.can_delete', false)
			->assertJsonPath('data.transitions', ['in_progress', 'blocked', 'abandoned'])
			->assertJsonPath('data.status_changes.0.to', 'todo')
			->json('data.id');

		$second = $this->task(['title' => 'Contournement du MFA']);
		$this->deleteJson("/api/v1/tasks/{$second}")->assertForbidden();
		Sanctum::actingAs($this->manager);
		$this->deleteJson("/api/v1/tasks/{$second}")->assertNoContent();
		Sanctum::actingAs($this->tester);
		$this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Fixation de session', 'phase_id' => $this->phaseId(PhaseCode::Exploitation)])
			->assertJsonPath('data.reference', 'T-003');

		// Fin prévue avant le début, liens et phase d'un autre test : refusés.
		$this->patchJson("/api/v1/tasks/{$first}", ['planned_end' => '2026-12-01T08:00:00Z'])
			->assertJsonValidationErrors(['planned_end' => 'La fin prévue ne peut pas précéder le début prévu.'], 'details');
		$other = $this->existingTest($this->client);
		$foreignVulnerability = $this->vulnerability($other);
		$this->patchJson("/api/v1/tasks/{$first}", ['vulnerability_ids' => [$foreignVulnerability]])->assertJsonValidationErrors('vulnerability_ids', 'details');
		$this->patchJson("/api/v1/tasks/{$first}", ['phase_id' => $this->phaseId(PhaseCode::Reconnaissance, $other)])->assertJsonValidationErrors('phase_id', 'details');

		// Un objectif supprimé disparaît des liens de la tâche.
		$this->deleteJson("/api/v1/objectives/{$objective}")->assertNoContent();
		$this->getJson("/api/v1/tasks/{$first}")->assertJsonPath('data.objectives', []);

		$this->getJson("/api/v1/tests/{$this->test->id}/tasks?sort=number&filter[phase_id]=".$this->phaseId(PhaseCode::Exploitation))
			->assertOk()
			->assertJsonCount(2, 'data')
			->assertJsonPath('data.1.reference', 'T-003');
		$this->getJson("/api/v1/tests/{$this->test->id}/tasks?filter[phase_id]=".$this->phaseId(PhaseCode::Reconnaissance))
			->assertJsonCount(0, 'data');
		$this->getJson("/api/v1/tests/{$this->test->id}/tasks?sort=number&page=2&limit=1&filter[status]=todo")
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.reference', 'T-003')
			->assertJsonPath('meta.last_page', 2);
		$this->getJson("/api/v1/tests/{$this->test->id}/tasks?filter[status]=perdue")->assertUnprocessable();

		// Le client final lit la tâche sans pouvoir la modifier ni changer son statut.
		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->getJson("/api/v1/tasks/{$first}")
			->assertOk()
			->assertJsonPath('data.can_manage', false)
			->assertJsonPath('data.transitions', []);
		$this->patchJson("/api/v1/tasks/{$first}", ['title' => 'Autre'])->assertForbidden();
		$this->move($first, ['status' => 'in_progress'])->assertForbidden();

		Sanctum::actingAs($this->member(TenantRole::Tester, Tenant::factory()->create()));
		$this->getJson("/api/v1/tasks/{$first}")->assertNotFound();
		$this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Intrusion', 'phase_id' => $this->phaseId(PhaseCode::Exploitation)])->assertNotFound();
	}

	/**
	 * Les statuts suivent les transitions de 11.08 : motif pour bloquer ou
	 * abandonner, résultat pour terminer, dates réelles fixées au démarrage et à
	 * la fin, vérification et réouverture d'une tâche vérifiée par le chef de
	 * projet seul, avec un commentaire pour rouvrir.
	 *
	 * @return void
	 */
	public function test_status_changes_follow_the_transitions_of_the_specification(): void
	{
		Sanctum::actingAs($this->tester);
		$task = $this->task();

		$this->move($task, ['status' => 'done', 'result' => 'not_vulnerable'])->assertJsonValidationErrors('status', 'details');
		$this->move($task, ['status' => 'blocked'])->assertJsonValidationErrors('reason', 'details');
		$this->move($task, ['status' => 'blocked', 'reason' => ' Attente de l\'accord de l\'hébergeur '])
			->assertOk()
			->assertJsonPath('data.status', 'blocked')
			->assertJsonPath('data.status_reason', 'Attente de l\'accord de l\'hébergeur')
			->assertJsonPath('data.actual_start', null);

		$started = $this->move($task, ['status' => 'in_progress'])
			->assertOk()
			->assertJsonPath('data.status_reason', null)
			->assertJsonPath('data.transitions', ['blocked', 'done', 'abandoned'])
			->json('data.actual_start');
		$this->assertNotNull($started);

		$this->move($task, ['status' => 'done'])->assertJsonValidationErrors('result', 'details');
		$this->move($task, ['status' => 'done', 'result' => 'vulnerable'])->assertJsonValidationErrors('result', 'details');
		$this->move($task, ['status' => 'done', 'result' => 'not_vulnerable'])
			->assertOk()
			->assertJsonPath('data.status', 'done')
			->assertJsonPath('data.result', 'not_vulnerable')
			->assertJsonPath('data.actual_start', $started)
			->assertJsonPath('data.transitions', ['in_progress']);

		// Vérification : chef de projet seulement ; une tâche vérifiée est figée pour l'équipe.
		$this->move($task, ['status' => 'verified'])->assertForbidden();
		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tasks/{$task}")->assertJsonPath('data.transitions', ['verified', 'in_progress']);
		$this->move($task, ['status' => 'verified'])->assertOk()->assertJsonPath('data.status', 'verified');
		Sanctum::actingAs($this->tester);
		$this->getJson("/api/v1/tasks/{$task}")->assertJsonPath('data.can_manage', false)->assertJsonPath('data.transitions', []);
		$this->patchJson("/api/v1/tasks/{$task}", ['title' => 'Autre titre'])->assertForbidden();
		$this->move($task, ['status' => 'in_progress', 'reason' => 'À reprendre'])->assertForbidden();

		Sanctum::actingAs($this->manager);
		$this->move($task, ['status' => 'in_progress'])->assertJsonValidationErrors('reason', 'details');
		$this->move($task, ['status' => 'in_progress', 'reason' => 'Le paramètre « sort » reste à tester.'])
			->assertOk()
			->assertJsonPath('data.status', 'in_progress')
			->assertJsonPath('data.result', 'not_vulnerable')
			->assertJsonPath('data.status_changes.0.comment', 'Le paramètre « sort » reste à tester.');

		// Un abandon efface le résultat ; une relance repart de « À faire ».
		$this->move($task, ['status' => 'abandoned', 'reason' => 'Hors périmètre'])
			->assertOk()
			->assertJsonPath('data.result', null)
			->assertJsonPath('data.status_reason', 'Hors périmètre');
		$this->patchJson("/api/v1/tasks/{$task}", ['result' => 'inconclusive'])->assertJsonValidationErrors('result', 'details');
		$this->move($task, ['status' => 'todo'])
			->assertOk()
			->assertJsonPath('data.status', 'todo')
			->assertJsonPath('data.status_reason', null)
			->assertJsonCount(8, 'data.status_changes');
	}

	/**
	 * « Vulnérable » exige une vulnérabilité liée, à la fin de la tâche comme
	 * lors d'une modification de sa fiche ; les passages de la fiche n'en
	 * changent pas le statut.
	 *
	 * @return void
	 */
	public function test_a_vulnerable_result_needs_a_linked_vulnerability(): void
	{
		Sanctum::actingAs($this->tester);
		$task = $this->task();
		$vulnerability = $this->vulnerability();

		$this->patchJson("/api/v1/tasks/{$task}", ['result' => 'vulnerable'])->assertJsonValidationErrors('result', 'details');
		$this->patchJson("/api/v1/tasks/{$task}", ['result' => 'vulnerable', 'vulnerability_ids' => [$vulnerability], 'time_spent' => 220])
			->assertOk()
			->assertJsonPath('data.result', 'vulnerable')
			->assertJsonPath('data.time_spent', 220)
			->assertJsonPath('data.status', 'todo');
		$this->patchJson("/api/v1/tasks/{$task}", ['vulnerability_ids' => []])->assertJsonValidationErrors('vulnerability_ids', 'details');
		$this->getJson("/api/v1/tasks/{$task}")->assertJsonPath('data.vulnerabilities.0.id', $vulnerability);

		$this->move($task, ['status' => 'in_progress'])->assertOk();
		$this->move($task, ['status' => 'done'])
			->assertOk()
			->assertJsonPath('data.result', 'vulnerable');
		$this->getJson("/api/v1/tests/{$this->test->id}/phases")
			->assertJsonPath('data.2.task_count', 1)
			->assertJsonPath('data.2.closed_task_count', 1);
	}

	/**
	 * Le résultat d'une tâche terminée ou vérifiée ne s'efface pas ; une tâche
	 * ne naît pas « Vulnérable » sans vulnérabilité ; la seule vulnérabilité liée
	 * à une tâche « Vulnérable » ne se supprime pas.
	 *
	 * @return void
	 */
	public function test_a_finished_task_keeps_a_justified_result(): void
	{
		Sanctum::actingAs($this->manager);
		$this->postJson("/api/v1/tests/{$this->test->id}/tasks", [
			'title' => 'Injection SQL',
			'phase_id' => $this->phaseId(PhaseCode::Exploitation),
			'result' => 'vulnerable',
		])->assertJsonValidationErrors('result', 'details');
		$first = $this->vulnerability();
		$second = $this->vulnerability();
		$task = $this->task(['vulnerability_ids' => [$first, $second]]);
		$this->move($task, ['status' => 'in_progress'])->assertOk();
		$this->move($task, ['status' => 'done', 'result' => 'vulnerable'])->assertOk();

		$this->patchJson("/api/v1/tasks/{$task}", ['result' => null])->assertJsonValidationErrors('result', 'details');
		$this->deleteJson("/api/v1/vulnerabilities/{$first}")->assertNoContent();
		$this->deleteJson("/api/v1/vulnerabilities/{$second}")
			->assertJsonValidationErrors(['vulnerability' => 'T-001'], 'details');

		$this->move($task, ['status' => 'verified'])->assertOk();
		$this->patchJson("/api/v1/tasks/{$task}", ['result' => null])->assertJsonValidationErrors('result', 'details');
		$this->patchJson("/api/v1/tasks/{$task}", ['result' => 'inconclusive'])->assertOk();
		$this->deleteJson("/api/v1/vulnerabilities/{$second}")->assertNoContent();
	}

	/**
	 * Les dates prévues reçues avec un décalage horaire sont ramenées en UTC
	 * avant leur contrôle ; une année hors plage est refusée.
	 *
	 * @return void
	 */
	public function test_planned_dates_are_stored_in_utc(): void
	{
		Sanctum::actingAs($this->tester);
		$task = $this->task(['planned_start' => '2026-12-02T14:00:00+02:00', 'planned_end' => '2026-12-02T13:00:00Z']);
		$this->getJson("/api/v1/tasks/{$task}")
			->assertJsonPath('data.planned_start', '2026-12-02T12:00:00Z')
			->assertJsonPath('data.planned_end', '2026-12-02T13:00:00Z');
		$this->patchJson("/api/v1/tasks/{$task}", ['planned_start' => '2026-12-02T13:30:00Z'])->assertJsonValidationErrors('planned_start', 'details');
		$this->patchJson("/api/v1/tasks/{$task}", ['planned_end' => '9999-01-01T00:00:00Z'])->assertJsonValidationErrors('planned_end', 'details');
	}

	/**
	 * Le retour arrière de la migration garde les vulnérabilités des phases
	 * ajoutées, dans la phase d'exploitation, puis la migration se rejoue. Sous
	 * MySQL et MariaDB, ces ordres valident la transaction du test :
	 * RefreshDatabase le détecte et recrée la base avant le test suivant.
	 *
	 * @return void
	 */
	public function test_the_migration_rolls_back_with_added_phases(): void
	{
		Sanctum::actingAs($this->manager);
		$phases = [];
		foreach (['Rapport', 'Restitution'] as $name) {
			$phases[] = $this->postJson("/api/v1/tests/{$this->test->id}/phases", ['name' => $name])->assertCreated()->json('data.id');
		}
		$vulnerability = $this->postJson("/api/v1/tests/{$this->test->id}/vulnerabilities", ['title' => 'Constat', 'phase_id' => $phases[0]])
			->assertCreated()->json('data.id');
		$exploitation = $this->phaseId(PhaseCode::Exploitation);

		// Les migrations suivantes (commentaires d'équipe, exécutions…) référencent les
		// tâches : elles sont annulées d'abord, dans l'ordre inverse, puis rejouées.
		$tasks = database_path('migrations/2026_12_20_000001_create_tasks_tables.php');
		$later = array_values(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $file) => strcmp(basename($file), basename($tasks)) > 0));
		$migrations = array_map(fn (string $file) => require $file, [$tasks, ...$later]);
		foreach (array_reverse($migrations) as $migration) {
			$migration->down();
		}
		$this->assertSame(5, DB::table('phases')->where('test_id', $this->test->id)->count());
		$this->assertSame($exploitation, DB::table('vulnerabilities')->where('id', $vulnerability)->value('phase_id'));
		foreach ($migrations as $migration) {
			$migration->up();
		}
		$this->assertTrue(Schema::hasColumn('phases', 'active'));
	}
}
