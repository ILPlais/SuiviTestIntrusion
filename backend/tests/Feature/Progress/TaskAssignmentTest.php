<?php

namespace Tests\Feature\Progress;

use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Attribution des tâches et verrou optimiste (deroulement-2, 11.06, 11.08) : le
 * chef de projet attribue une tâche à un ou plusieurs membres de l'équipe, un
 * membre prend une tâche libre ; une tâche ouverte dont plus aucun assigné
 * n'est disponible est signalée au chef de projet ; une écriture préparée sur
 * une version dépassée est refusée (409).
 */
class TaskAssignmentTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente du test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Test d'intrusion ouvert par le chef de projet, membre de son équipe.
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
	 * Testeuse membre de l'équipe du test.
	 *
	 * @var User
	 */
	private User $alice;

	/**
	 * Testeur membre de l'équipe du test.
	 *
	 * @var User
	 */
	private User $bob;

	/**
	 * Crée l'organisation, le test et son équipe : chef de projet et deux testeurs.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
		$this->manager = $this->member(TenantRole::ProjectManager, 'Camille Martin');
		$this->alice = $this->member(TenantRole::Tester, 'Alice Durand');
		$this->bob = $this->member(TenantRole::Tester, 'Bob Leroy');
		$this->test = PenetrationTest::withoutTenantRestriction(function (): PenetrationTest {
			$test = PenetrationTest::open(PenetrationTest::factory()->raw(['tenant_id' => $this->client->id]), $this->manager);
			foreach ([$this->alice, $this->bob] as $user) {
				$member = new TestMember(['user_id' => $user->id, 'role' => TenantRole::Tester]);
				$member->tenant_id = $this->client->id;
				$test->members()->save($member);
			}

			return $test;
		});
	}

	/**
	 * Crée un compte rattaché à l'organisation cliente, hors de l'équipe du test.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @param string $name Nom du compte.
	 * @return User
	 */
	private function member(TenantRole $role, string $name): User
	{
		$user = User::factory()->create(['name' => $name]);
		$user->tenants()->attach($this->client->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Déclare une tâche dans la première phase du test, au nom du chef de projet.
	 *
	 * @param string $title Titre de la tâche.
	 * @return string Identifiant de la tâche.
	 */
	private function task(string $title = 'Injection SQL'): string
	{
		Sanctum::actingAs($this->manager);
		$phase = $this->getJson("/api/v1/tests/{$this->test->id}/phases")->json('data.0.id');

		return (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => $title, 'phase_id' => $phase])
			->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
	}

	/**
	 * Attribue une tâche à des comptes.
	 *
	 * @param string $task Identifiant de la tâche.
	 * @param list<User> $users Comptes assignés.
	 * @param array<string, mixed> $fields Champs ajoutés (version chargée).
	 * @return TestResponse<\Illuminate\Http\JsonResponse>
	 */
	private function assign(string $task, array $users, array $fields = []): TestResponse
	{
		return $this->putJson("/api/v1/tasks/{$task}/assignees", ['user_ids' => array_map(fn (User $user) => $user->id, $users), ...$fields]);
	}

	/**
	 * Le chef de projet attribue une tâche à plusieurs membres de l'équipe, puis
	 * la libère ; un compte hors de l'équipe ou désactivé est refusé, un testeur
	 * n'attribue pas.
	 *
	 * @return void
	 */
	public function test_the_project_manager_assigns_members_of_the_team(): void
	{
		$task = $this->task();
		$this->getJson("/api/v1/tasks/{$task}")
			->assertJsonPath('data.can_assign', true)
			->assertJsonPath('data.assignable.*.name', ['Alice Durand', 'Bob Leroy', 'Camille Martin']);

		$this->assign($task, [$this->bob, $this->alice])
			->assertOk()
			->assertJsonPath('data.assignees.*.name', ['Alice Durand', 'Bob Leroy'])
			->assertJsonPath('data.assignees.0.available', true)
			->assertJsonPath('data.can_claim', false)
			->assertJsonPath('data.version', 2)
			->assertJsonPath('data.updated_by', 'Camille Martin');
		// Même liste : rien n'est écrit, la version ne change pas.
		$this->assign($task, [$this->alice, $this->bob])->assertOk()->assertJsonPath('data.version', 2);

		$outsider = $this->member(TenantRole::Tester, 'Dominique Petit');
		$this->assign($task, [$outsider])->assertJsonValidationErrors('user_ids', 'details');
		$this->bob->forceFill(['deactivated_at' => now()])->save();
		$this->assign($task, [$this->alice, $this->bob])->assertOk();
		$this->assign($task, [])->assertOk()->assertJsonPath('data.assignees', []);
		$this->assign($task, [$this->bob])->assertJsonValidationErrors('user_ids', 'details');

		Sanctum::actingAs($this->alice);
		$this->assign($task, [$this->alice])->assertForbidden();
		$this->getJson("/api/v1/tasks/{$task}")
			->assertJsonPath('data.can_assign', false)
			->assertJsonPath('data.assignable', []);

		Sanctum::actingAs(User::factory()->create());
		$this->assign($task, [])->assertNotFound();
	}

	/**
	 * Un membre de l'équipe prend une tâche libre ; une tâche déjà prise (409),
	 * achevée (422) ou d'un test dont il n'est pas membre (403) lui est refusée.
	 *
	 * @return void
	 */
	public function test_a_member_claims_a_free_task(): void
	{
		$task = $this->task();
		Sanctum::actingAs($this->alice);
		$this->getJson("/api/v1/tasks/{$task}")->assertJsonPath('data.can_claim', true);
		$this->postJson("/api/v1/tasks/{$task}/claim")
			->assertOk()
			->assertJsonPath('data.assignees.*.name', ['Alice Durand'])
			->assertJsonPath('data.can_claim', false)
			->assertJsonPath('data.version', 2);

		Sanctum::actingAs($this->bob);
		$this->postJson("/api/v1/tasks/{$task}/claim")->assertConflict()->assertJsonPath('code', 'conflict');

		$abandoned = $this->task('Fixation de session');
		$this->postJson("/api/v1/tasks/{$abandoned}/status", ['status' => 'abandoned', 'reason' => 'Hors périmètre'])->assertOk();
		Sanctum::actingAs($this->bob);
		$this->getJson("/api/v1/tasks/{$abandoned}")->assertJsonPath('data.can_claim', false);
		$this->postJson("/api/v1/tasks/{$abandoned}/claim")->assertJsonValidationErrors('status', 'details');

		$free = $this->task('Contournement du MFA');
		foreach ([TenantRole::Tester, TenantRole::Client] as $role) {
			Sanctum::actingAs($this->member($role, 'Hors équipe'));
			$this->getJson("/api/v1/tasks/{$free}")->assertJsonPath('data.can_claim', false);
			$this->postJson("/api/v1/tasks/{$free}/claim")->assertForbidden();
		}
	}

	/**
	 * Les tâches ouvertes dont le seul assigné est désactivé, ou retiré de
	 * l'équipe, sont signalées au chef de projet ; une tâche partagée avec un
	 * membre disponible, libre ou achevée ne l'est pas ; la réactivation du
	 * compte ou une réattribution lève le signalement.
	 *
	 * @return void
	 */
	public function test_tasks_left_without_an_available_assignee_are_reported(): void
	{
		$alone = $this->task('Seule');
		$shared = $this->task('Partagée');
		$finished = $this->task('Achevée');
		$this->task('Libre');
		$this->assign($alone, [$this->alice])->assertOk();
		$this->assign($shared, [$this->alice, $this->bob])->assertOk();
		$this->assign($finished, [$this->alice])->assertOk();
		$this->postJson("/api/v1/tasks/{$finished}/status", ['status' => 'in_progress'])->assertOk();
		$this->postJson("/api/v1/tasks/{$finished}/status", ['status' => 'done', 'result' => 'not_vulnerable'])->assertOk();
		$this->getJson("/api/v1/tests/{$this->test->id}/unattended-tasks")->assertOk()->assertJsonCount(0, 'data');

		$administrator = User::factory()->create(['is_instance_admin' => true]);
		Sanctum::actingAs($administrator);
		$this->postJson("/api/v1/users/{$this->alice->id}/deactivate")->assertOk();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/unattended-tasks")
			->assertOk()
			->assertJsonPath('data.*.title', ['Seule'])
			->assertJsonPath('data.0.unattended', true)
			->assertJsonPath('data.0.assignees.0.available', false);
		$this->getJson("/api/v1/tests/{$this->test->id}")->assertJsonPath('data.unattended_task_count', 1);

		// Bob quitte l'équipe : la tâche partagée n'a plus personne non plus.
		$this->deleteJson("/api/v1/tests/{$this->test->id}/members/{$this->bob->id}")->assertNoContent();
		$this->getJson("/api/v1/tests/{$this->test->id}/unattended-tasks")->assertJsonPath('data.*.title', ['Seule', 'Partagée']);

		$this->assign($shared, [$this->manager])->assertOk()->assertJsonPath('data.unattended', false);
		$this->alice->forceFill(['deactivated_at' => null])->save();
		$this->getJson("/api/v1/tests/{$this->test->id}/unattended-tasks")->assertJsonCount(0, 'data');

		// Le signalement est réservé au chef de projet : l'état d'un compte ne se
		// devine pas depuis la fiche d'une tâche.
		$this->bob->forceFill(['deactivated_at' => now()])->save();
		$this->assign($alone, [$this->bob])->assertJsonValidationErrors('user_ids', 'details');
		$this->alice->forceFill(['deactivated_at' => now()])->save();
		$this->getJson("/api/v1/tasks/{$alone}")->assertJsonPath('data.unattended', true);
		Sanctum::actingAs($this->member(TenantRole::Client, 'Client final'));
		$this->getJson("/api/v1/tasks/{$alone}")
			->assertOk()
			->assertJsonPath('data.unattended', false)
			->assertJsonPath('data.assignees.0.available', true);
		$this->alice->forceFill(['deactivated_at' => null])->save();
		Sanctum::actingAs($this->alice);
		$this->getJson("/api/v1/tests/{$this->test->id}/unattended-tasks")->assertForbidden();
		$this->getJson("/api/v1/tests/{$this->test->id}")->assertJsonPath('data.unattended_task_count', 0);
	}

	/**
	 * Une fiche, un statut ou une attribution préparés sur une version dépassée
	 * sont refusés (409) sans rien écrire ; avec la version relue, ou sans
	 * version, l'écriture passe.
	 *
	 * @return void
	 */
	public function test_a_write_on_an_outdated_version_is_refused(): void
	{
		$task = $this->task();
		Sanctum::actingAs($this->alice);
		$this->patchJson("/api/v1/tasks/{$task}", ['title' => 'Injection SQL sur /api/accounts', 'version' => 1])
			->assertOk()
			->assertJsonPath('data.version', 2)
			->assertJsonPath('data.updated_by', 'Alice Durand');

		Sanctum::actingAs($this->manager);
		$this->patchJson("/api/v1/tasks/{$task}", ['title' => 'Autre titre', 'version' => 1])
			->assertConflict()
			->assertJsonPath('code', 'conflict');
		$this->postJson("/api/v1/tasks/{$task}/status", ['status' => 'in_progress', 'version' => 1])->assertConflict();
		$this->assign($task, [$this->bob], ['version' => 1])->assertConflict();
		$this->getJson("/api/v1/tasks/{$task}")
			->assertJsonPath('data.title', 'Injection SQL sur /api/accounts')
			->assertJsonPath('data.status', 'todo')
			->assertJsonPath('data.assignees', [])
			->assertJsonPath('data.version', 2);

		$this->postJson("/api/v1/tasks/{$task}/status", ['status' => 'in_progress', 'version' => 2])->assertOk()->assertJsonPath('data.version', 3);
		$this->assign($task, [$this->bob], ['version' => 3])->assertOk()->assertJsonPath('data.version', 4);
		$this->patchJson("/api/v1/tasks/{$task}", ['title' => 'Autre titre'])->assertOk()->assertJsonPath('data.version', 5);
	}

	/**
	 * Supprimer une entité liée (objectif, machine et ses services,
	 * vulnérabilité) retire le lien et fait avancer la version de la tâche : une
	 * fiche ouverte avant reçoit un conflit (409), et non un refus de validation
	 * sur un lien qui n'existe plus. Les autres tâches ne bougent pas.
	 *
	 * @return void
	 */
	public function test_deleting_a_linked_entity_outdates_the_task(): void
	{
		$task = $this->task();
		$other = $this->task('Autre tâche');
		$base = "/api/v1/tests/{$this->test->id}";
		$objective = $this->postJson("{$base}/objectives", ['title' => 'Lire les comptes'])->assertCreated()->json('data.id');
		$host = $this->postJson("{$base}/scope-objects", ['type' => 'host', 'address' => '203.0.113.10'])->assertCreated()->json('data.id');
		$service = $this->postJson("{$base}/scope-objects", ['type' => 'service', 'parent_id' => $host, 'protocol' => 'tcp', 'port' => 443])->assertCreated()->json('data.id');
		$phase = $this->getJson("{$base}/phases")->json('data.0.id');
		$vulnerability = $this->postJson("{$base}/vulnerabilities", ['title' => 'Injection SQL', 'phase_id' => $phase])->assertCreated()->json('data.id');
		$links = ['objective_ids' => [$objective], 'scope_object_ids' => [$service], 'vulnerability_ids' => [$vulnerability]];
		$this->patchJson("/api/v1/tasks/{$task}", $links)->assertOk()->assertJsonPath('data.version', 2);

		$this->deleteJson("/api/v1/objectives/{$objective}")->assertNoContent();
		$this->patchJson("/api/v1/tasks/{$task}", [...$links, 'title' => 'Titre', 'version' => 2])->assertConflict();
		$this->deleteJson("/api/v1/scope-objects/{$host}")->assertNoContent();
		$this->deleteJson("/api/v1/vulnerabilities/{$vulnerability}")->assertNoContent();

		$this->getJson("/api/v1/tasks/{$task}")
			->assertJsonPath('data.version', 5)
			->assertJsonPath('data.objectives', [])
			->assertJsonPath('data.scope_objects', [])
			->assertJsonPath('data.vulnerabilities', []);
		$this->getJson("/api/v1/tasks/{$other}")->assertJsonPath('data.version', 1);
	}
}
