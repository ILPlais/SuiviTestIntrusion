<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\QuestionType;
use App\Enums\ScopeModule;
use App\Enums\TestType;
use App\Http\Controllers\Controller;
use App\Models\QuestionnaireQuestion;
use App\Models\QuestionnaireSection;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Catalogue du questionnaire d'engagement d'une organisation (engagement-3,
 * 11.05) : lecture et modification par son administrateur (administrateur
 * d'instance ou chef de projet de l'organisation, comme la fiche).
 *
 * Rubriques : ajouter, renommer, masquer, déplacer, condition d'affichage.
 * Questions : ajouter, modifier (libellé, aide, type de réponse, options,
 * ouverture au client, sous-module suggéré, condition), masquer, déplacer,
 * retirer. Les réponses déjà données gardent leur libellé (test_answers).
 * Chaque modification est auditée.
 */
class QuestionnaireCatalogController extends Controller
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
	 * Catalogue complet de l'organisation, rubriques et questions masquées comprises.
	 *
	 * @param Tenant $tenant Organisation résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Tenant $tenant): JsonResponse
	{
		Gate::authorize('update', $tenant);
		$sections = QuestionnaireSection::query()->where('tenant_id', $tenant->id)
			->with('questions')->orderBy('position')->orderBy('id')->get();

		return new JsonResponse(['data' => $sections->map(fn (QuestionnaireSection $section) => self::presentSection($section, withHidden: true))->all()]);
	}

	/**
	 * Ajoute une rubrique en fin de catalogue.
	 *
	 * @param Request $request Requête portant le titre et la condition.
	 * @param Tenant $tenant Organisation.
	 * @return JsonResponse
	 */
	public function storeSection(Request $request, Tenant $tenant): JsonResponse
	{
		Gate::authorize('update', $tenant);
		$valid = $request->validate($this->sectionRules($request, $tenant->id, creating: true));
		$section = new QuestionnaireSection($valid);
		$section->tenant_id = $tenant->id;
		$section->position = (int) QuestionnaireSection::query()->where('tenant_id', $tenant->id)->max('position') + 1;
		$section->save();
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['section' => $section->id, 'title' => $section->title]);

		return new JsonResponse(['data' => self::presentSection($section->load('questions'), withHidden: true)], 201);
	}

	/**
	 * Modifie une rubrique : titre, masquage, condition.
	 *
	 * @param Request $request Requête portant les champs modifiés.
	 * @param QuestionnaireSection $section Rubrique.
	 * @return JsonResponse
	 */
	public function updateSection(Request $request, QuestionnaireSection $section): JsonResponse
	{
		$tenant = $this->tenantOf($section->tenant_id);
		$section->fill($request->validate($this->sectionRules($request, $tenant->id, creating: false)))->save();
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['section' => $section->id] + $section->getChanges());

		return new JsonResponse(['data' => self::presentSection($section->load('questions'), withHidden: true)]);
	}

	/**
	 * Déplace une rubrique d'un rang vers le haut ou vers le bas.
	 *
	 * @param Request $request Requête portant la direction.
	 * @param QuestionnaireSection $section Rubrique.
	 * @return JsonResponse
	 */
	public function moveSection(Request $request, QuestionnaireSection $section): JsonResponse
	{
		$tenant = $this->tenantOf($section->tenant_id);
		$direction = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];
		$this->swap(QuestionnaireSection::query()->where('tenant_id', $tenant->id)->orderBy('position')->orderBy('id')->get()->all(), $section->id, $direction);
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['section' => $section->id, 'moved' => $direction]);

		return new JsonResponse(null, 204);
	}

	/**
	 * Ajoute une question en fin de rubrique.
	 *
	 * @param Request $request Requête portant la question.
	 * @param QuestionnaireSection $section Rubrique.
	 * @return JsonResponse
	 */
	public function storeQuestion(Request $request, QuestionnaireSection $section): JsonResponse
	{
		$tenant = $this->tenantOf($section->tenant_id);
		$question = new QuestionnaireQuestion($this->questionAttributes($request, $tenant->id, null));
		$question->tenant_id = $tenant->id;
		$question->section_id = $section->id;
		$question->position = (int) $section->questions()->max('position') + 1;
		$question->save();
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['question' => $question->id, 'label' => $question->label]);

		return new JsonResponse(['data' => self::presentQuestion($question)], 201);
	}

	/**
	 * Modifie une question ; les réponses déjà données gardent leur libellé.
	 *
	 * @param Request $request Requête portant la question.
	 * @param QuestionnaireQuestion $question Question.
	 * @return JsonResponse
	 */
	public function updateQuestion(Request $request, QuestionnaireQuestion $question): JsonResponse
	{
		$tenant = $this->tenantOf($question->tenant_id);
		$question->fill($this->questionAttributes($request, $tenant->id, $question))->save();
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['question' => $question->id] + array_diff_key($question->getChanges(), ['updated_at' => true]));

		return new JsonResponse(['data' => self::presentQuestion($question)]);
	}

	/**
	 * Déplace une question d'un rang dans sa rubrique.
	 *
	 * @param Request $request Requête portant la direction.
	 * @param QuestionnaireQuestion $question Question.
	 * @return JsonResponse
	 */
	public function moveQuestion(Request $request, QuestionnaireQuestion $question): JsonResponse
	{
		$tenant = $this->tenantOf($question->tenant_id);
		$direction = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];
		$this->swap(QuestionnaireQuestion::query()->where('section_id', $question->section_id)->orderBy('position')->orderBy('id')->get()->all(), $question->id, $direction);
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, after: ['question' => $question->id, 'moved' => $direction]);

		return new JsonResponse(null, 204);
	}

	/**
	 * Retire une question du catalogue ; les conditions qui la citent sont
	 * levées, les réponses déjà données restent avec leur libellé.
	 *
	 * @param QuestionnaireQuestion $question Question.
	 * @return JsonResponse
	 */
	public function destroyQuestion(QuestionnaireQuestion $question): JsonResponse
	{
		$tenant = $this->tenantOf($question->tenant_id);
		DB::transaction(function () use ($question): void {
			foreach ([QuestionnaireSection::query(), QuestionnaireQuestion::query()] as $query) {
				foreach ($query->where('tenant_id', $question->tenant_id)->whereNotNull('condition')->get() as $dependent) {
					if ((int) ($dependent->condition['question'] ?? 0) === $question->id) {
						$dependent->condition = null;
						$dependent->save();
					}
				}
			}
			$question->delete();
		});
		$this->audit->record(AuditAction::QuestionnaireUpdated, $tenant, before: ['question' => $question->id, 'label' => $question->label]);

		return new JsonResponse(null, 204);
	}

	/**
	 * Représentation d'une rubrique et de ses questions.
	 *
	 * @param QuestionnaireSection $section Rubrique, questions chargées.
	 * @param bool $withHidden Vrai pour garder les questions masquées (catalogue).
	 * @return array<string, mixed>
	 */
	public static function presentSection(QuestionnaireSection $section, bool $withHidden): array
	{
		return [
			'id' => $section->id,
			'title' => $section->title,
			'module' => $section->module,
			'position' => $section->position,
			'hidden' => $section->hidden,
			'condition' => $section->condition,
			'questions' => $section->questions
				->filter(fn (QuestionnaireQuestion $question) => $withHidden || ! $question->hidden)
				->map(fn (QuestionnaireQuestion $question) => self::presentQuestion($question))
				->values()->all(),
		];
	}

	/**
	 * Représentation d'une question du catalogue.
	 *
	 * @param QuestionnaireQuestion $question Question.
	 * @return array<string, mixed>
	 */
	public static function presentQuestion(QuestionnaireQuestion $question): array
	{
		return [
			'id' => $question->id,
			'section_id' => $question->section_id,
			'label' => $question->label,
			'help' => $question->help,
			'answer_type' => $question->answer_type->value,
			'options' => $question->options ?? [],
			'client_editable' => $question->client_editable,
			'condition' => $question->condition,
			'suggests' => $question->suggests,
			'position' => $question->position,
			'hidden' => $question->hidden,
		];
	}

	/**
	 * Organisation d'un élément du catalogue, après contrôle du droit de modifier.
	 *
	 * @param string $tenantId Organisation de l'élément.
	 * @return Tenant
	 */
	private function tenantOf(string $tenantId): Tenant
	{
		$tenant = Tenant::query()->findOrFail($tenantId);
		Gate::authorize('update', $tenant);

		return $tenant;
	}

	/**
	 * Règles d'une rubrique.
	 *
	 * @param Request $request Requête portant la rubrique.
	 * @param string $tenantId Organisation (questions citables).
	 * @param bool $creating Vrai à la création (titre obligatoire).
	 * @return array<string, list<mixed>>
	 */
	private function sectionRules(Request $request, string $tenantId, bool $creating): array
	{
		return [
			'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
			'module' => ['sometimes', 'nullable', Rule::enum(ScopeModule::class)],
			'hidden' => ['sometimes', 'boolean'],
		] + $this->conditionRules($request, $tenantId);
	}

	/**
	 * Règles d'une condition d'affichage : une question de l'organisation et
	 * les valeurs attendues, ou des types de test.
	 *
	 * @param Request $request Requête portant la condition.
	 * @param string $tenantId Organisation.
	 * @return array<string, list<mixed>>
	 */
	private function conditionRules(Request $request, string $tenantId): array
	{
		// Sans condition (absente ou retirée), seules les règles de forme s'appliquent.
		if (! is_array($request->input('condition'))) {
			return ['condition' => ['sometimes', 'nullable', 'array']];
		}

		return [
			'condition' => ['sometimes', 'nullable', 'array'],
			'condition.question' => ['required_without:condition.test_type', 'prohibits:condition.test_type', 'integer', Rule::exists('questionnaire_questions', 'id')->where('tenant_id', $tenantId)],
			'condition.in' => ['required_with:condition.question', 'array', 'min:1', 'max:30'],
			'condition.in.*' => ['string', 'max:60'],
			'condition.test_type' => ['required_without:condition.question', 'array', 'min:1'],
			'condition.test_type.*' => [Rule::enum(TestType::class)],
		];
	}

	/**
	 * Attributs validés d'une question ; une question ne peut se citer elle-même.
	 *
	 * @param Request $request Requête portant la question.
	 * @param string $tenantId Organisation.
	 * @param QuestionnaireQuestion|null $question Question modifiée (null à la création).
	 * @return array<string, mixed>
	 */
	private function questionAttributes(Request $request, string $tenantId, ?QuestionnaireQuestion $question): array
	{
		$creating = $question === null;
		$valid = $request->validate([
			'label' => [$creating ? 'required' : 'sometimes', 'string', 'max:500'],
			'help' => ['sometimes', 'nullable', 'string', 'max:2000'],
			'answer_type' => [$creating ? 'required' : 'sometimes', Rule::enum(QuestionType::class)],
			'options' => ['sometimes', 'nullable', 'array', 'max:30'],
			'options.*.value' => ['required', 'string', 'max:60', 'distinct'],
			'options.*.label' => ['required', 'string', 'max:200'],
			'options.*.suggests' => ['sometimes', 'nullable', Rule::enum(ScopeModule::class)],
			'client_editable' => ['sometimes', 'boolean'],
			'suggests' => ['sometimes', 'nullable', Rule::enum(ScopeModule::class)],
			'hidden' => ['sometimes', 'boolean'],
		] + $this->conditionRules($request, $tenantId));

		$type = QuestionType::from($valid['answer_type'] ?? $question?->answer_type->value);
		$options = array_key_exists('options', $valid) ? $valid['options'] : $question?->options;
		if ($type->hasOptions() && ($options === null || $options === [])) {
			throw ValidationException::withMessages(['options' => __('validation.custom.options.required_for_choices')]);
		}
		if (! $type->hasOptions()) {
			$valid['options'] = null;
		} elseif (isset($valid['options'])) {
			// Option sans suggestion : clé omise, comme dans le catalogue initial.
			$valid['options'] = array_map(fn (array $option) => array_filter($option, fn ($value) => $value !== null), $valid['options']);
		}
		if ($question !== null && (int) ($valid['condition']['question'] ?? 0) === $question->id) {
			throw ValidationException::withMessages(['condition.question' => __('validation.custom.condition.self')]);
		}

		return $valid;
	}

	/**
	 * Échange la position d'un élément avec son voisin, puis renumérote.
	 *
	 * @param list<QuestionnaireSection|QuestionnaireQuestion> $items Éléments ordonnés.
	 * @param int $id Élément déplacé.
	 * @param string $direction « up » ou « down ».
	 * @return void
	 */
	private function swap(array $items, int $id, string $direction): void
	{
		$index = array_search($id, array_map(fn ($item) => $item->id, $items), true);
		$target = $direction === 'up' ? $index - 1 : $index + 1;
		if ($index === false || ! isset($items[$target])) {
			return;
		}
		[$items[$index], $items[$target]] = [$items[$target], $items[$index]];
		DB::transaction(function () use ($items): void {
			foreach ($items as $position => $item) {
				if ($item->position !== $position + 1) {
					$item->position = $position + 1;
					$item->save();
				}
			}
		});
	}
}
