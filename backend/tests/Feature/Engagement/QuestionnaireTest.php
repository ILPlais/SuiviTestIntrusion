<?php

namespace Tests\Feature\Engagement;

use App\Engagement\DefaultQuestionnaire;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\PenetrationTest;
use App\Models\QuestionnaireQuestion;
use App\Models\Tenant;
use App\Models\TestAnswer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Questionnaire d'engagement (engagement-3, 11.05) : catalogue par
 * organisation copié à sa création et modifié par son administrateur,
 * réponses par test avec libellés figés, rubriques ouvertes au client,
 * conditions d'affichage, avancement et sous-modules suggérés.
 */
class QuestionnaireTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation, avec le catalogue initial.
	 *
	 * @var Tenant
	 */
	private Tenant $tenant;

	/**
	 * Chef de projet de l'organisation.
	 *
	 * @var User
	 */
	private User $manager;

	/**
	 * Test en boîte grise de l'organisation.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Organisation avec le catalogue initial, chef de projet et test en boîte grise.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();
		$this->tenant = Tenant::factory()->create();
		DefaultQuestionnaire::copyTo($this->tenant->id);
		$this->manager = $this->member(TenantRole::ProjectManager);
		Sanctum::actingAs($this->manager);
		$this->test = PenetrationTest::query()->findOrFail($this->postJson('/api/v1/tests', [
			'tenant_id' => $this->tenant->id,
			'reference' => 'PT-1',
			'title' => 'Test externe',
			'type' => 'grey_box',
			'exposure' => 'external',
		])->assertCreated()->json('data.id'));
	}

	/**
	 * Compte rattaché à l'organisation avec un rôle.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @return User
	 */
	private function member(TenantRole $role): User
	{
		$user = User::factory()->create();
		$user->tenants()->attach($this->tenant->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Identifiant d'une question du catalogue de l'organisation, par libellé.
	 *
	 * @param string $start Début du libellé.
	 * @return int
	 */
	private function question(string $start): int
	{
		return (int) QuestionnaireQuestion::query()->where('tenant_id', $this->tenant->id)->where('label', 'like', "{$start}%")->value('id');
	}

	/**
	 * Enregistre des réponses au questionnaire du test.
	 *
	 * @param array<int, mixed> $answers Valeur par question.
	 * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
	 */
	private function answer(array $answers): TestResponse
	{
		return $this->putJson("/api/v1/tests/{$this->test->id}/questionnaire", [
			'answers' => array_map(fn (int $id, mixed $value) => ['question_id' => $id, 'value' => $value], array_keys($answers), $answers),
		]);
	}

	/**
	 * Une organisation créée reçoit sa copie du catalogue initial.
	 *
	 * @return void
	 */
	public function test_a_new_organisation_receives_the_initial_catalogue(): void
	{
		Sanctum::actingAs(User::factory()->create(['is_instance_admin' => true]));
		$id = $this->postJson('/api/v1/tenants', ['name' => 'Nouvelle banque'])->assertCreated()->json('data.id');

		$catalogue = $this->getJson("/api/v1/tenants/{$id}/questionnaire")->assertOk();
		$this->assertSame('Test d’intrusion', $catalogue->json('data.0.title'));
		$this->assertSame('Contacts d’urgence', $catalogue->json('data.10.title'));
		/** @var list<array{client_editable: bool}> $emergency */
		$emergency = $catalogue->json('data.10.questions');
		$this->assertSame([true], array_values(array_unique(array_column($emergency, 'client_editable'))));
	}

	/**
	 * Conditions, avancement et suggestions : les rubriques applicatives
	 * suivent le périmètre déclaré, l'attaque physique le type de test.
	 *
	 * @return void
	 */
	public function test_conditions_progress_and_suggestions_follow_the_answers(): void
	{
		$initial = $this->getJson("/api/v1/tests/{$this->test->id}/questionnaire")->assertOk()->assertJsonPath('data.can_manage', true);
		$total = $initial->json('data.progress.total');
		$this->assertSame(0, $initial->json('data.progress.answered'));

		$scope = $this->question('Quel est le périmètre du test');
		$wifi = $this->question('Des réseaux Wi-Fi');
		$response = $this->answer([$scope => ['applications', 'ip_ranges', 'applications'], $wifi => 'yes'])->assertOk();
		// Rubrique « Applications » affichée (9 questions) ; « Cloud » et « Attaque physique » non.
		$this->assertSame($total + 9, $response->json('data.progress.total'));
		$this->assertSame(2, $response->json('data.progress.answered'));
		$this->assertSame(['network', 'applications', 'radio'], array_column($response->json('data.suggestions'), 'module'));
		// Valeur relue par le modèle : une colonne JSON ne se compare pas en SQL sous PostgreSQL.
		$this->assertSame(['ip_ranges', 'applications'], TestAnswer::query()->where('question_id', $scope)->sole()->value);

		// Une valeur hors des options est refusée ; une valeur vide retire la réponse.
		$this->answer([$scope => ['satellite']])->assertUnprocessable();
		$this->answer([$wifi => null])->assertOk()->assertJsonPath('data.progress.answered', 1);
		$this->assertSame(1, AuditEvent::query()->where('action', 'test.questionnaire_answered')->count() - 1);
	}

	/**
	 * Le client remplit seulement les rubriques ouvertes au client ; le
	 * testeur lit sans répondre.
	 *
	 * @return void
	 */
	public function test_the_client_fills_only_the_questions_opened_to_the_client(): void
	{
		$emergency = $this->question('En cas de problème majeur');
		$why = $this->question('Pourquoi avez-vous besoin');

		Sanctum::actingAs($this->member(TenantRole::Client));
		$view = $this->getJson("/api/v1/tests/{$this->test->id}/questionnaire")->assertOk()->assertJsonPath('data.can_manage', false);
		/** @var list<array{questions: list<array{id: int, can_answer: bool}>}> $sections */
		$sections = $view->json('data.sections');
		$questions = array_column(array_merge(...array_column($sections, 'questions')), null, 'id');
		$this->assertTrue($questions[$emergency]['can_answer']);
		$this->assertFalse($questions[$why]['can_answer']);
		$this->answer([$emergency => 'Astreinte : 01 23 45 67 89'])->assertOk();
		$this->answer([$why => 'Audit annuel'])->assertUnprocessable()->assertJsonValidationErrors('answers.0.question_id', 'details');

		Sanctum::actingAs($this->member(TenantRole::Tester));
		$this->getJson("/api/v1/tests/{$this->test->id}/questionnaire")->assertOk();
		$this->answer([$emergency => 'Autre'])->assertForbidden();

		// Le chef de projet relit et peut tout modifier.
		Sanctum::actingAs($this->manager);
		$this->answer([$emergency => 'Astreinte : 01 23 45 67 00', $why => 'Audit annuel'])->assertOk()
			->assertJsonPath('data.progress.answered', 2);
	}

	/**
	 * L'administrateur modifie le catalogue de son organisation ; les
	 * réponses déjà données gardent leur libellé, même question retirée.
	 *
	 * @return void
	 */
	public function test_the_catalogue_is_edited_and_answers_keep_their_label(): void
	{
		$why = $this->question('Pourquoi avez-vous besoin');
		$this->answer([$why => 'Audit annuel'])->assertOk();
		$section = (int) QuestionnaireQuestion::query()->findOrFail($why)->section_id;

		$this->patchJson("/api/v1/questionnaire-questions/{$why}", ['label' => 'Motif du test ?'])->assertOk();
		$this->assertDatabaseHas('test_answers', ['question_id' => $why, 'question_label' => 'Pourquoi avez-vous besoin d’un test d’intrusion sur votre environnement ?']);

		// Nouvelle question à choix, conditionnée, ouverte au client, puis déplacée.
		$this->postJson("/api/v1/questionnaire-sections/{$section}/questions", ['label' => 'Langue du rapport ?', 'answer_type' => 'choice'])
			->assertUnprocessable()->assertJsonValidationErrors('options', 'details');
		$created = $this->postJson("/api/v1/questionnaire-sections/{$section}/questions", [
			'label' => 'Langue du rapport ?',
			'answer_type' => 'choice',
			'options' => [['value' => 'fr', 'label' => 'Français'], ['value' => 'en', 'label' => 'Anglais', 'suggests' => null]],
			'client_editable' => true,
			'condition' => ['question' => $why, 'in' => ['x']],
		])->assertCreated()->json('data');
		$this->patchJson("/api/v1/questionnaire-questions/{$created['id']}", ['condition' => ['question' => $created['id'], 'in' => ['fr']]])
			->assertUnprocessable();
		$this->postJson("/api/v1/questionnaire-questions/{$created['id']}/move", ['direction' => 'up'])->assertNoContent();
		$catalogue = $this->getJson("/api/v1/tenants/{$this->tenant->id}/questionnaire")->assertOk();
		$labels = array_column($catalogue->json('data.0.questions'), 'label');
		$this->assertSame('Langue du rapport ?', $labels[count($labels) - 2]);

		// Retirer la question citée lève la condition ; la réponse reste, archivée.
		$this->deleteJson("/api/v1/questionnaire-questions/{$why}")->assertNoContent();
		$this->assertNull(QuestionnaireQuestion::query()->findOrFail($created['id'])->condition);
		$this->getJson("/api/v1/tests/{$this->test->id}/questionnaire")->assertOk()
			->assertJsonPath('data.archived.0.question_label', 'Pourquoi avez-vous besoin d’un test d’intrusion sur votre environnement ?')
			->assertJsonPath('data.archived.0.value', 'Audit annuel');

		// Rubrique masquée : absente du questionnaire du test, présente au catalogue.
		$this->patchJson("/api/v1/questionnaire-sections/{$section}", ['hidden' => true])->assertOk();
		$this->assertNotSame('Test d’intrusion', $this->getJson("/api/v1/tests/{$this->test->id}/questionnaire")->json('data.sections.0.title'));
		$this->assertTrue(AuditEvent::query()->where('action', 'tenant.questionnaire_updated')->exists());

		// Un testeur ne modifie pas le catalogue.
		Sanctum::actingAs($this->member(TenantRole::Tester));
		$this->getJson("/api/v1/tenants/{$this->tenant->id}/questionnaire")->assertForbidden();
		$this->patchJson("/api/v1/questionnaire-sections/{$section}", ['hidden' => false])->assertForbidden();
	}
}
