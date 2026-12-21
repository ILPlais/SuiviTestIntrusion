<?php

namespace Tests\Feature\Progress;

use App\Audit\AuditLog;
use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Historique des modifications métier (deroulement-5, 11.08 « Collaboration ») :
 * champ, ancienne et nouvelle valeur, auteur et date, sur le test, les tâches,
 * les vulnérabilités et les mesures ; lu par l'équipe seulement ; aucun secret
 * en clair.
 */
class ChangeHistoryTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente du test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Test d'intrusion ouvert par le chef de projet.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Chef de projet de l'organisation.
	 *
	 * @var User
	 */
	private User $manager;

	/**
	 * Crée l'organisation et le test.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
		$this->manager = $this->member(TenantRole::ProjectManager, 'Camille Martin');
		$this->test = PenetrationTest::withoutTenantRestriction(
			fn (): PenetrationTest => PenetrationTest::open(PenetrationTest::factory()->raw(['tenant_id' => $this->client->id, 'title' => 'Audit initial']), $this->manager),
		);
	}

	/**
	 * Crée un compte rattaché à l'organisation cliente.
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
	 * Lignes de l'historique d'une entité, de la plus récente à la plus ancienne.
	 *
	 * @param string $type Type de l'entité.
	 * @param string $id Identifiant de l'entité.
	 * @return list<array<string, mixed>>
	 */
	private function history(string $type, string $id): array
	{
		return $this->getJson("/api/v1/tests/{$this->test->id}/history?filter[subject_type]={$type}&filter[subject_id]={$id}")
			->assertOk()->json('data');
	}

	/**
	 * Chaque modification d'un champ ajoute une ligne lisible ; les colonnes de
	 * service ne sont pas tracées.
	 *
	 * @return void
	 */
	public function test_changes_of_the_main_entities_are_recorded(): void
	{
		Sanctum::actingAs($this->manager);
		$phases = $this->getJson("/api/v1/tests/{$this->test->id}/phases")->collect('data');
		$exploitation = $phases->firstWhere('code', PhaseCode::Exploitation->value)['id'];
		$reconnaissance = $phases->firstWhere('code', PhaseCode::Reconnaissance->value)['id'];

		$this->patchJson("/api/v1/tests/{$this->test->id}", ['title' => 'Audit externe'])->assertOk();
		$test = $this->history('test', $this->test->id);
		$this->assertCount(1, $test);
		$this->assertSame(['field' => 'title', 'old_value' => 'Audit initial', 'new_value' => 'Audit externe', 'author' => 'Camille Martin'], array_intersect_key($test[0], array_flip(['field', 'old_value', 'new_value', 'author'])));
		$this->assertNotNull($test[0]['changed_at']);

		$task = (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Injection SQL', 'phase_id' => $exploitation])->json('data.id');
		$this->assertSame([], $this->history('task', $task));
		$this->patchJson("/api/v1/tasks/{$task}", ['title' => 'Injection SQL aveugle', 'phase_id' => $reconnaissance, 'version' => 1])->assertOk();
		$this->postJson("/api/v1/tasks/{$task}/status", ['status' => 'in_progress'])->assertOk();
		/** @var array<string, string|null> $fields */
		$fields = array_column($this->history('task', $task), 'new_value', 'field');
		$this->assertSame('Injection SQL aveugle', $fields['title']);
		$this->assertSame('reconnaissance', $fields['phase_id']);
		$this->assertSame('in_progress', $fields['status']);
		$this->assertArrayHasKey('actual_start', $fields);
		$this->assertArrayNotHasKey('version', $fields);
		$this->assertArrayNotHasKey('updated_by', $fields);
		$this->putJson("/api/v1/tasks/{$task}/assignees", ['user_ids' => [$this->manager->id]])->assertOk();
		$this->assertSame(['assignees', null, 'Camille Martin'], array_values(array_intersect_key($this->history('task', $task)[0], array_flip(['field', 'old_value', 'new_value']))));

		$vulnerability = (string) $this->postJson("/api/v1/tests/{$this->test->id}/vulnerabilities", ['title' => 'Exécution de code', 'phase_id' => $exploitation])->json('data.id');
		$this->patchJson("/api/v1/vulnerabilities/{$vulnerability}", ['cve_ids' => ['CVE-2024-3094']])->assertOk();
		$this->assertSame('CVE-2024-3094', $this->history('vulnerability', $vulnerability)[0]['new_value']);

		$this->patchJson("/api/v1/vulnerabilities/{$vulnerability}/remediation", ['resources' => ['https://example.org/a', 'https://example.org/b']])->assertOk();
		$remediation = $this->history('remediation', $vulnerability);
		$this->assertCount(1, $remediation);
		$this->assertSame(['resources', 'https://example.org/a, https://example.org/b'], [$remediation[0]['field'], $remediation[0]['new_value']]);
	}

	/**
	 * Un champ dont le nom désigne un secret est masqué.
	 *
	 * @return void
	 */
	public function test_secret_fields_are_masked(): void
	{
		Sanctum::actingAs($this->manager);
		$phase = $this->getJson("/api/v1/tests/{$this->test->id}/phases")->json('data.0.id');
		$id = (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Jeton', 'phase_id' => $phase])->json('data.id');
		/** @var Task $task */
		$task = Task::query()->findOrFail($id);

		// Modification simulée d'un champ secret, sans colonne réelle : seules les
		// valeurs calculées par le trait sont vérifiées.
		$task->setAttribute('api_token', 'abc123');
		$task->syncChanges();
		$task->recordHistory();

		$entry = $this->history('task', $id)[0];
		$this->assertSame(['api_token', null, AuditLog::REDACTED], [$entry['field'], $entry['old_value'], $entry['new_value']]);
		$this->assertDatabaseMissing('change_history', ['new_value' => 'abc123']);
	}

	/**
	 * Le client final ne lit pas l'historique ; une organisation étrangère ne
	 * trouve pas le test.
	 *
	 * @return void
	 */
	public function test_history_is_reserved_to_the_team(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Client, 'Client final'));
		$this->getJson("/api/v1/tests/{$this->test->id}/history")->assertForbidden();

		$stranger = User::factory()->create();
		$stranger->tenants()->attach(Tenant::factory()->create()->id, ['role' => TenantRole::ProjectManager->value]);
		Sanctum::actingAs($stranger);
		$this->getJson("/api/v1/tests/{$this->test->id}/history")->assertNotFound();

		Sanctum::actingAs($this->manager);
		$this->getJson("/api/v1/tests/{$this->test->id}/history?filter[subject_type]=user")->assertUnprocessable();
	}
}
