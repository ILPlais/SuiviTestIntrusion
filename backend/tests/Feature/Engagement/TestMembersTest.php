<?php

namespace Tests\Feature\Engagement;

use App\Enums\AuditAction;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Équipe d'un test (engagement-9, 13.05) : l'auteur entre dans l'équipe à la
 * création ; le chef de projet affecte et désaffecte les chefs de projet et
 * testeurs de l'organisation, jamais le client final ; l'équipe et ses clés
 * publiques se lisent pour chiffrer les preuves ; chaque changement est audité.
 */
class TestMembersTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente de test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Crée l'organisation cliente.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
	}

	/**
	 * Crée un membre d'une organisation avec un rôle, et une clé publique factice.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @param Tenant|null $tenant Organisation ; par défaut, l'organisation cliente.
	 * @return User
	 */
	private function member(TenantRole $role, ?Tenant $tenant = null): User
	{
		$user = User::factory()->create();
		$user->forceFill([
			'public_key' => "-----BEGIN PGP PUBLIC KEY BLOCK-----\n{$user->id}\n-----END PGP PUBLIC KEY BLOCK-----",
			'key_fingerprint' => hash('sha256', (string) $user->id),
		])->save();
		$user->tenants()->attach(($tenant ?? $this->client)->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Crée un test par l'API, au nom de son auteur.
	 *
	 * @param User $author Chef de projet ou administrateur.
	 * @return PenetrationTest
	 */
	private function openTest(User $author): PenetrationTest
	{
		Sanctum::actingAs($author);
		$id = $this->postJson('/api/v1/tests', [
			'tenant_id' => $this->client->id,
			'reference' => 'PT-'.uniqid(),
			'title' => 'Test interne',
			'type' => 'grey_box',
			'exposure' => 'internal',
		])->assertCreated()->json('data.id');

		return PenetrationTest::query()->findOrFail($id);
	}

	/**
	 * L'auteur entre dans l'équipe à la création du test, avec sa clé publique.
	 *
	 * @return void
	 */
	public function test_the_author_joins_the_team_when_the_test_is_created(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$test = $this->openTest($manager);

		$this->getJson("/api/v1/tests/{$test->id}/members")
			->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.user_id', $manager->id)
			->assertJsonPath('data.0.role', 'project_manager')
			->assertJsonPath('data.0.key_fingerprint', $manager->key_fingerprint)
			->assertJsonPath('data.0.public_key', $manager->public_key);
	}

	/**
	 * Un administrateur d'instance qui crée un test entre dans son équipe comme chef de projet.
	 *
	 * @return void
	 */
	public function test_an_instance_admin_author_joins_as_project_manager(): void
	{
		$admin = User::factory()->create();
		$admin->forceFill(['is_instance_admin' => true])->save();
		$test = $this->openTest($admin);

		$this->getJson("/api/v1/tests/{$test->id}/members")
			->assertOk()
			->assertJsonPath('data.0.user_id', $admin->id)
			->assertJsonPath('data.0.role', 'project_manager');
	}

	/**
	 * Le chef de projet affecte un testeur ; l'affectation est auditée.
	 *
	 * @return void
	 */
	public function test_a_project_manager_assigns_a_tester(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$tester = $this->member(TenantRole::Tester);
		$test = $this->openTest($manager);

		$this->postJson("/api/v1/tests/{$test->id}/members", ['user_id' => $tester->id])
			->assertCreated()
			->assertJsonPath('data.user_id', $tester->id)
			->assertJsonPath('data.role', 'tester');

		$this->assertTrue(TestMember::query()->where('test_id', $test->id)->where('user_id', $tester->id)->exists());
		$event = AuditEvent::query()->where('action', AuditAction::TestMemberAdded)->sole();
		// assertEquals : MySQL range les clés d'un objet JSON dans son propre ordre.
		$this->assertEquals(['user_id' => $tester->id, 'role' => 'tester'], $event->after);
	}

	/**
	 * Le client final, un utilisateur d'une autre organisation et un membre déjà
	 * affecté sont refusés.
	 *
	 * @return void
	 */
	public function test_clients_strangers_and_duplicates_cannot_be_assigned(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$client = $this->member(TenantRole::Client);
		$stranger = $this->member(TenantRole::Tester, Tenant::factory()->create());
		$test = $this->openTest($manager);

		foreach ([$client->id, $stranger->id, $manager->id, 999999] as $userId) {
			$this->postJson("/api/v1/tests/{$test->id}/members", ['user_id' => $userId])
				->assertUnprocessable()
				->assertJsonValidationErrors('user_id', 'details');
		}
		$this->assertSame(1, TestMember::query()->count());
	}

	/**
	 * Un testeur lit l'équipe mais ne la modifie pas.
	 *
	 * @return void
	 */
	public function test_only_managers_change_the_team(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$tester = $this->member(TenantRole::Tester);
		$other = $this->member(TenantRole::Tester);
		$test = $this->openTest($manager);

		Sanctum::actingAs($tester);
		$this->getJson("/api/v1/tests/{$test->id}/members")->assertOk();
		$this->postJson("/api/v1/tests/{$test->id}/members", ['user_id' => $other->id])->assertForbidden();
		$this->deleteJson("/api/v1/tests/{$test->id}/members/{$manager->id}")->assertForbidden();
		$this->getJson("/api/v1/tests/{$test->id}/members/candidates")->assertForbidden();
	}

	/**
	 * Les candidats sont les chefs de projet et testeurs de l'organisation pas
	 * encore affectés ; le client final n'y figure pas.
	 *
	 * @return void
	 */
	public function test_candidates_exclude_clients_and_current_members(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$tester = $this->member(TenantRole::Tester);
		$this->member(TenantRole::Client);
		$this->member(TenantRole::Tester, Tenant::factory()->create());
		$test = $this->openTest($manager);

		$this->getJson("/api/v1/tests/{$test->id}/members/candidates")
			->assertOk()
			->assertJsonCount(1, 'data')
			->assertJsonPath('data.0.user_id', $tester->id)
			->assertJsonPath('data.0.role', 'tester');
	}

	/**
	 * Le chef de projet désaffecte un membre ; la désaffectation est auditée.
	 *
	 * @return void
	 */
	public function test_a_project_manager_removes_a_member(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$tester = $this->member(TenantRole::Tester);
		$test = $this->openTest($manager);
		$this->postJson("/api/v1/tests/{$test->id}/members", ['user_id' => $tester->id])->assertCreated();

		$this->deleteJson("/api/v1/tests/{$test->id}/members/{$tester->id}")->assertNoContent();
		$this->deleteJson("/api/v1/tests/{$test->id}/members/{$tester->id}")->assertNotFound();

		$this->assertFalse(TestMember::query()->where('user_id', $tester->id)->exists());
		$event = AuditEvent::query()->where('action', AuditAction::TestMemberRemoved)->sole();
		// assertEquals : MySQL range les clés d'un objet JSON dans son propre ordre.
		$this->assertEquals(['user_id' => $tester->id, 'role' => 'tester'], $event->before);
	}

	/**
	 * L'équipe d'un test étranger est introuvable.
	 *
	 * @return void
	 */
	public function test_a_foreign_test_team_is_not_found(): void
	{
		$manager = $this->member(TenantRole::ProjectManager);
		$test = $this->openTest($manager);

		Sanctum::actingAs($this->member(TenantRole::ProjectManager, Tenant::factory()->create()));
		$this->getJson("/api/v1/tests/{$test->id}/members")->assertNotFound();
	}
}
