<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Engagement\QuestionnaireState;
use App\Enums\AuditAction;
use App\Enums\QuestionType;
use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\QuestionnaireQuestion;
use App\Models\QuestionnaireSection;
use App\Models\TestAnswer;
use App\Models\User;
use App\Policies\PenetrationTestPolicy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Questionnaire d'engagement d'un test (engagement-3, 11.05) : catalogue de
 * l'organisation du test, réponses, avancement et sous-modules suggérés.
 *
 * Droits (décision de Lionel) : le chef de projet (ou l'administrateur)
 * répond à tout et relit ; le client final de l'organisation remplit les
 * rubriques ouvertes au client (contacts d'urgence, équipements fragiles,
 * horaires interdits…) ; les testeurs lisent. Les réponses gardent le
 * libellé de la question au moment de la réponse ; un enregistrement est
 * audité.
 */
class TestQuestionnaireController extends Controller
{
	/**
	 * Reçoit le journal d'audit.
	 *
	 * @param AuditLog $audit Journal d'audit.
	 */
	public function __construct(private readonly AuditLog $audit)
	{
	}

	/**
	 * Questionnaire du test : rubriques et questions non masquées avec leurs
	 * conditions (évaluées aussi par la SPA pendant la saisie), réponses,
	 * avancement, suggestions et réponses à des questions retirées.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, PenetrationTest $test): JsonResponse
	{
		return new JsonResponse(['data' => $this->present($test, $this->user($request))]);
	}

	/**
	 * Enregistre des réponses ; une valeur vide retire la réponse.
	 *
	 * @param Request $request Requête portant les réponses ({question_id, value}).
	 * @param PenetrationTest $test Test.
	 * @return JsonResponse
	 */
	public function save(Request $request, PenetrationTest $test): JsonResponse
	{
		$user = $this->user($request);
		$manages = $this->manages($user, $test);
		abort_unless($manages || $user->roleIn($test->tenant_id) === TenantRole::Client, 403);
		$valid = $request->validate([
			'answers' => ['required', 'array', 'min:1', 'max:100'],
			'answers.*.question_id' => ['required', 'integer', 'distinct'],
			'answers.*.value' => ['present'],
		]);

		$questions = $this->questions($test)->keyBy('id');
		$changed = [];
		foreach ($valid['answers'] as $index => $entry) {
			/** @var QuestionnaireQuestion|null $question */
			$question = $questions->get((int) $entry['question_id']);
			if ($question === null || (! $manages && ! $question->client_editable)) {
				throw ValidationException::withMessages(["answers.{$index}.question_id" => [__('validation.custom.answers.not_answerable')]]);
			}
			Validator::make(['value' => $entry['value']], ['value' => QuestionnaireState::rules($question)], [], ['value' => $question->label])->validate();
			$changed[$question->id] = $this->normalize($question, $entry['value']);
		}

		DB::transaction(function () use ($changed, $questions, $test, $user): void {
			foreach ($changed as $questionId => $value) {
				/** @var QuestionnaireQuestion $question */
				$question = $questions->get($questionId);
				$query = TestAnswer::query()->where('test_id', $test->id)->where('question_id', $questionId);
				if (! QuestionnaireState::filled($value)) {
					$query->delete();
					continue;
				}
				$answer = $query->first() ?? new TestAnswer(['question_id' => $questionId]);
				$answer->tenant_id = $test->tenant_id;
				$answer->test_id = $test->id;
				// Libellés au moment de la réponse : le catalogue peut changer ensuite.
				$answer->section_title = $question->section->title;
				$answer->question_label = $question->label;
				$answer->value = $value;
				$answer->answered_by = $user->id;
				$answer->save();
			}
		});
		$this->audit->record(AuditAction::QuestionnaireAnswered, $test, after: ['questions' => array_keys($changed)]);

		return new JsonResponse(['data' => $this->present($test, $user)]);
	}

	/**
	 * Valeur enregistrée : les choix multiples sans doublon, dans l'ordre des
	 * options ; un nombre en entier ; une prise de connaissance en booléen.
	 *
	 * @param QuestionnaireQuestion $question Question répondue.
	 * @param mixed $value Valeur reçue, validée.
	 * @return mixed
	 */
	private function normalize(QuestionnaireQuestion $question, mixed $value): mixed
	{
		return match (true) {
			$value === null => null,
			$question->answer_type === QuestionType::MultiChoice => array_values(array_filter(
				array_map(fn (array $option) => $option['value'], $question->options ?? []),
				fn (string $option) => in_array($option, (array) $value, true),
			)),
			$question->answer_type === QuestionType::Number => (int) $value,
			$question->answer_type === QuestionType::Acknowledgement => filter_var($value, FILTER_VALIDATE_BOOLEAN),
			is_string($value) => trim($value),
			default => $value,
		};
	}

	/**
	 * Rubriques non masquées du catalogue de l'organisation du test, avec
	 * leurs questions non masquées.
	 *
	 * @param PenetrationTest $test Test.
	 * @return Collection<int, QuestionnaireSection>
	 */
	private function sections(PenetrationTest $test): Collection
	{
		return QuestionnaireSection::query()->where('tenant_id', $test->tenant_id)->where('hidden', false)
			->with(['questions' => fn ($query) => $query->where('hidden', false)])
			->orderBy('position')->orderBy('id')->get();
	}

	/**
	 * Questions non masquées du questionnaire du test, rubrique chargée.
	 *
	 * @param PenetrationTest $test Test.
	 * @return Collection<int, QuestionnaireQuestion>
	 */
	private function questions(PenetrationTest $test): Collection
	{
		return $this->sections($test)->flatMap(fn (QuestionnaireSection $section) => $section->questions->each(
			fn (QuestionnaireQuestion $question) => $question->setRelation('section', $section),
		))->values();
	}

	/**
	 * Représentation du questionnaire d'un test pour l'utilisateur.
	 *
	 * @param PenetrationTest $test Test.
	 * @param User $user Utilisateur courant.
	 * @return array<string, mixed>
	 */
	private function present(PenetrationTest $test, User $user): array
	{
		$sections = $this->sections($test);
		$answers = TestAnswer::query()->where('test_id', $test->id)->with('author')->get();
		$byQuestion = $answers->whereNotNull('question_id')->keyBy('question_id');
		$state = new QuestionnaireState($test, $sections, $byQuestion->map(fn (TestAnswer $answer) => $answer->value)->all());
		$manages = $this->manages($user, $test);
		$client = ! $manages && $user->roleIn($test->tenant_id) === TenantRole::Client;
		$shown = $sections->flatMap(fn (QuestionnaireSection $section) => $section->questions->pluck('id'))->all();

		return [
			'test_type' => $test->type->value,
			'can_manage' => $manages,
			'sections' => $sections->map(fn (QuestionnaireSection $section) => [
				...QuestionnaireCatalogController::presentSection($section, withHidden: false),
				'questions' => $section->questions->map(fn (QuestionnaireQuestion $question) => [
					...QuestionnaireCatalogController::presentQuestion($question),
					'can_answer' => $manages || ($client && $question->client_editable),
					'answer' => $this->presentAnswer($byQuestion->get($question->id)),
				])->all(),
			])->all(),
			'progress' => $state->progress(),
			'suggestions' => $state->suggestions(),
			// Réponses à des questions retirées ou masquées depuis : gardées pour la trace.
			'archived' => $this->archived($answers, $shown),
		];
	}

	/**
	 * Réponses à des questions retirées ou masquées, avec leurs libellés figés.
	 *
	 * @param EloquentCollection<int, TestAnswer> $answers Réponses du test.
	 * @param list<int> $shown Questions affichées.
	 * @return list<array<string, mixed>>
	 */
	private function archived(EloquentCollection $answers, array $shown): array
	{
		$archived = [];
		foreach ($answers as $answer) {
			if (! in_array($answer->question_id, $shown, true)) {
				$archived[] = ['section_title' => $answer->section_title, 'question_label' => $answer->question_label] + (array) $this->presentAnswer($answer);
			}
		}

		return $archived;
	}

	/**
	 * Représentation d'une réponse.
	 *
	 * @param TestAnswer|null $answer Réponse, ou null.
	 * @return array{value: mixed, answered_by: string|null, updated_at: string}|null
	 */
	private function presentAnswer(?TestAnswer $answer): ?array
	{
		return $answer === null ? null : [
			'value' => $answer->value,
			'answered_by' => $answer->author?->name,
			'updated_at' => $answer->updated_at->toIso8601ZuluString(),
		];
	}

	/**
	 * Vrai si l'utilisateur dirige le test (chef de projet, administrateur).
	 *
	 * @param User $user Utilisateur.
	 * @param PenetrationTest $test Test.
	 * @return bool
	 */
	private function manages(User $user, PenetrationTest $test): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Utilisateur authentifié.
	 *
	 * @param Request $request Requête courante.
	 * @return User
	 */
	private function user(Request $request): User
	{
		/** @var User $user */
		$user = $request->user();

		return $user;
	}
}
