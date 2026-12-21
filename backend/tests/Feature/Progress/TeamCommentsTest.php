<?php

namespace Tests\Feature\Progress;

use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Commentaires d'équipe et mentions (deroulement-4, 11.08 « Collaboration ») :
 * un fil par test, tâche, vulnérabilité et mesure, réservé à l'équipe ; les
 * mentions désignent des membres disponibles de l'équipe du test ; un
 * commentaire se retire par son auteur ou par le chef de projet.
 */
class TeamCommentsTest extends TestCase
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
	 * Chef de projet de l'organisation, membre de l'équipe du test.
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
	 * Testeur de l'organisation, hors de l'équipe du test.
	 *
	 * @var User
	 */
	private User $bob;

	/**
	 * Crée l'organisation, le test et son équipe (chef de projet et Alice).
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
			$member = new TestMember(['user_id' => $this->alice->id, 'role' => TenantRole::Tester]);
			$member->tenant_id = $this->client->id;
			$test->members()->save($member);

			return $test;
		});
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
	 * Identifiant d'une phase du test.
	 *
	 * @param PhaseCode $code Code de la phase.
	 * @return string
	 */
	private function phase(PhaseCode $code): string
	{
		return (string) $this->getJson("/api/v1/tests/{$this->test->id}/phases")
			->collect('data')->firstWhere('code', $code->value)['id'];
	}

	/**
	 * Déclare une tâche et une vulnérabilité, au nom du chef de projet.
	 *
	 * @return array{0: string, 1: string} Identifiants de la tâche et de la vulnérabilité.
	 */
	private function subjects(): array
	{
		Sanctum::actingAs($this->manager);
		$task = (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Injection SQL', 'phase_id' => $this->phase(PhaseCode::Exploitation)])
			->assertCreated()->json('data.id');
		$vulnerability = (string) $this->postJson("/api/v1/tests/{$this->test->id}/vulnerabilities", ['title' => 'Exécution de code', 'phase_id' => $this->phase(PhaseCode::Exploitation)])
			->assertCreated()->json('data.id');

		return [$task, $vulnerability];
	}

	/**
	 * Chaque sujet a son propre fil ; les mentions sont enregistrées et les
	 * membres mentionnables sont ceux de l'équipe du test.
	 *
	 * @return void
	 */
	public function test_each_subject_has_its_own_thread_with_mentions(): void
	{
		[$task, $vulnerability] = $this->subjects();
		$threads = [
			"/api/v1/tests/{$this->test->id}/comments",
			"/api/v1/tasks/{$task}/comments",
			"/api/v1/vulnerabilities/{$vulnerability}/comments",
			"/api/v1/vulnerabilities/{$vulnerability}/remediation/comments",
		];

		Sanctum::actingAs($this->alice);
		foreach ($threads as $index => $thread) {
			$this->postJson($thread, ['body' => "  Message {$index} pour @Camille Martin  ", 'mentions' => [$this->manager->id]])
				->assertCreated()
				->assertJsonPath('data.body', "Message {$index} pour @Camille Martin")
				->assertJsonPath('data.author', 'Alice Durand')
				->assertJsonPath('data.mentions.0.name', 'Camille Martin')
				->assertJsonPath('data.can_delete', true);
		}

		foreach ($threads as $index => $thread) {
			$this->getJson($thread)
				->assertOk()
				->assertJsonCount(1, 'data')
				->assertJsonPath('data.0.body', "Message {$index} pour @Camille Martin")
				->assertJsonPath('meta.mentionable', [
					['id' => $this->alice->id, 'name' => 'Alice Durand'],
					['id' => $this->manager->id, 'name' => 'Camille Martin'],
				]);
		}
		$this->assertDatabaseCount('team_comment_mentions', 4);
	}

	/**
	 * Une mention hors de l'équipe du test, ou un texte vide, est refusée.
	 *
	 * @return void
	 */
	public function test_mentions_are_limited_to_the_team_of_the_test(): void
	{
		Sanctum::actingAs($this->alice);
		$thread = "/api/v1/tests/{$this->test->id}/comments";

		$this->postJson($thread, ['body' => 'Bob, tu peux voir ?', 'mentions' => [$this->bob->id]])
			->assertUnprocessable()->assertJsonPath('details.mentions.0', __('validation.custom.mentions.not_member'));
		$this->postJson($thread, ['body' => 'Inconnu', 'mentions' => [999999]])->assertUnprocessable();
		$this->postJson($thread, ['body' => '   '])->assertUnprocessable();
		$this->postJson($thread, ['body' => str_repeat('a', 4001)])->assertUnprocessable();
		$this->assertDatabaseCount('team_comments', 0);
	}

	/**
	 * Le client final ne lit ni n'écrit les fils ; une organisation étrangère
	 * ne les trouve pas.
	 *
	 * @return void
	 */
	public function test_threads_are_reserved_to_the_team(): void
	{
		$thread = "/api/v1/tests/{$this->test->id}/comments";
		Sanctum::actingAs($this->alice);
		$comment = (string) $this->postJson($thread, ['body' => 'Point interne'])->assertCreated()->json('data.id');

		Sanctum::actingAs($this->member(TenantRole::Client, 'Client final'));
		$this->getJson($thread)->assertForbidden();
		$this->postJson($thread, ['body' => 'Question'])->assertForbidden();
		$this->deleteJson("/api/v1/team-comments/{$comment}")->assertForbidden();

		$stranger = User::factory()->create();
		$stranger->tenants()->attach(Tenant::factory()->create()->id, ['role' => TenantRole::ProjectManager->value]);
		Sanctum::actingAs($stranger);
		$this->getJson($thread)->assertNotFound();
		$this->deleteJson("/api/v1/team-comments/{$comment}")->assertNotFound();
	}

	/**
	 * Un commentaire se retire par son auteur ou par le chef de projet, pas par
	 * un autre testeur.
	 *
	 * @return void
	 */
	public function test_a_comment_is_removed_by_its_author_or_the_project_manager(): void
	{
		$thread = "/api/v1/tests/{$this->test->id}/comments";
		Sanctum::actingAs($this->alice);
		$first = (string) $this->postJson($thread, ['body' => 'Premier'])->json('data.id');
		$second = (string) $this->postJson($thread, ['body' => 'Second'])->json('data.id');

		Sanctum::actingAs($this->bob);
		$this->getJson($thread)->assertOk()->assertJsonPath('data.0.can_delete', false);
		$this->deleteJson("/api/v1/team-comments/{$first}")->assertForbidden();

		Sanctum::actingAs($this->alice);
		$this->deleteJson("/api/v1/team-comments/{$first}")->assertNoContent();
		Sanctum::actingAs($this->manager);
		$this->getJson($thread)->assertJsonPath('data.0.can_delete', true);
		$this->deleteJson("/api/v1/team-comments/{$second}")->assertNoContent();
		$this->assertDatabaseCount('team_comments', 0);
	}

	/**
	 * Le fil d'une tâche disparaît avec elle ; un texte hostile est rendu tel quel.
	 *
	 * @return void
	 */
	public function test_a_thread_follows_its_subject(): void
	{
		[$task] = $this->subjects();
		$this->postJson("/api/v1/tasks/{$task}/comments", ['body' => '<img src=x onerror=alert(1)>'])
			->assertCreated()->assertJsonPath('data.body', '<img src=x onerror=alert(1)>');

		$this->deleteJson("/api/v1/tasks/{$task}")->assertNoContent();
		$this->assertDatabaseCount('team_comments', 0);
	}
}
