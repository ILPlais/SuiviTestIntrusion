<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskResult;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Objective;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\ScopeObject;
use App\Models\Task;
use App\Models\TaskStatusChange;
use App\Models\User;
use App\Models\Vulnerability;
use App\Policies\PenetrationTestPolicy;
use App\Policies\ScopeObjectPolicy;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tâches d'un test (deroulement-1, 11.08 « Tâches ») ; droits dans TaskPolicy.
 *
 * Routes imbriquées « shallow » : la liste et la déclaration passent par le
 * test (`/tests/{test}/tasks`), la fiche, la modification, le changement de
 * statut et la suppression par la tâche (`/tasks/{task}`). Le filtre global
 * des modèles rend un test ou une tâche d'une organisation étrangère
 * introuvable (404).
 *
 * Le statut ne change que par `POST /tasks/{task}/status` (Task::changeStatus()) ;
 * la fiche porte le titre, la description, la phase, les dates prévues, le
 * temps passé, le résultat et les liens vers les objectifs, les objets du
 * périmètre et les vulnérabilités du même test. Chaque tâche est présentée
 * avec les statuts que l'utilisateur peut lui donner (`transitions`), pour que
 * l'interface ne propose que ceux-là.
 */
class TaskController extends Controller
{
	/** Relations chargées pour présenter une tâche. */
	private const RELATIONS = ['assignees:id,name', 'objectives:id,number,title', 'scopeObjects:id,type,label', 'vulnerabilities:id,reference,title'];

	/**
	 * Tâches du test, dans l'ordre de leur numéro ; filtre facultatif par phase.
	 *
	 * @param Request $request Requête courante (`phase_id` facultatif).
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		$valid = $request->validate(['phase_id' => ['sometimes', 'string', 'max:26']]);
		$rights = $this->rights($request, $test->tenant_id);
		$tasks = $test->tasks()
			->with(self::RELATIONS)
			->when(isset($valid['phase_id']), fn ($query) => $query->where('phase_id', $valid['phase_id']))
			->get();

		return new JsonResponse([
			'data' => $tasks->map(fn (Task $task) => $this->present($task, $rights))->all(),
		]);
	}

	/**
	 * Une tâche, avec l'historique de ses statuts.
	 *
	 * @param Request $request Requête courante.
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, Task $task): JsonResponse
	{
		return new JsonResponse(['data' => $this->detail($task, $this->rights($request, $task->tenant_id))]);
	}

	/**
	 * Déclare une tâche « À faire » dans une phase active du test (équipe du test).
	 *
	 * @param Request $request Requête portant les champs de la fiche et ses liens.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [Task::class, $test]);

		$valid = $request->validate($this->rules($test, 'required'));
		$this->checkPlannedDates($valid['planned_start'] ?? null, $valid['planned_end'] ?? null);
		/** @var User $user */
		$user = $request->user();
		$task = Task::declare($test, $this->fields($valid), $this->links($valid), $user);

		return new JsonResponse(['data' => $this->detail($task, $this->rights($request, $test->tenant_id))], 201);
	}

	/**
	 * Modifie la fiche d'une tâche ; le numéro et le statut ne changent pas
	 * ici. La ligne du test est verrouillée, comme pour la déclaration : une
	 * tâche ne passe pas dans une phase qu'on désactive au même moment.
	 *
	 * @param Request $request Requête portant les champs modifiés.
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, Task $task): JsonResponse
	{
		Gate::authorize('update', $task);

		/** @var PenetrationTest $test */
		$test = $task->test()->firstOrFail();
		$valid = $request->validate($this->rules($test, 'sometimes'));

		$task = DB::transaction(function () use ($task, $test, $valid): Task {
			PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			/** @var Task $locked */
			$locked = Task::query()->whereKey($task->id)->firstOrFail();
			if (isset($valid['phase_id']) && $valid['phase_id'] !== $locked->phase_id && ! $this->activePhase($test, $valid['phase_id'])) {
				throw ValidationException::withMessages(['phase_id' => __('validation.custom.phase_id.inactive')]);
			}

			$locked->fill($this->fields($valid));
			$this->checkPlannedDates($locked->planned_start, $locked->planned_end);
			if ($locked->result !== null && $locked->status === TaskStatus::Abandoned) {
				throw ValidationException::withMessages(['result' => __('validation.custom.result.abandoned')]);
			}
			$locked->save();
			$locked->syncLinks($this->links($valid));
			// Invariant de 11.08 : un résultat « Vulnérable » a au moins une vulnérabilité liée.
			if ($locked->result === TaskResult::Vulnerable && ! $locked->vulnerabilities()->exists()) {
				throw ValidationException::withMessages([
					array_key_exists('result', $valid) ? 'result' : 'vulnerability_ids' => __('validation.custom.result.vulnerable'),
				]);
			}

			return $locked;
		}, 3);

		return new JsonResponse(['data' => $this->detail($task, $this->rights($request, $task->tenant_id))]);
	}

	/**
	 * Fait passer la tâche à un autre statut (11.08) ; voir Task::changeStatus().
	 *
	 * @param Request $request Requête portant le statut visé, le motif et le résultat.
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function changeStatus(Request $request, Task $task): JsonResponse
	{
		Gate::authorize('changeStatus', $task);

		$valid = $request->validate([
			'status' => ['required', Rule::enum(TaskStatus::class)],
			'reason' => ['nullable', 'string', 'max:1000'],
			'result' => ['nullable', Rule::enum(TaskResult::class)],
		]);
		/** @var User $user */
		$user = $request->user();
		$task = $task->changeStatus(
			TaskStatus::from($valid['status']),
			$valid['reason'] ?? null,
			isset($valid['result']) ? TaskResult::from($valid['result']) : null,
			$user,
			Gate::allows('verify', $task),
		);

		return new JsonResponse(['data' => $this->detail($task, $this->rights($request, $task->tenant_id))]);
	}

	/**
	 * Supprime la tâche (chef de projet) ; son numéro n'est pas réattribué.
	 *
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroy(Task $task): JsonResponse
	{
		Gate::authorize('delete', $task);

		$task->delete();

		return new JsonResponse(null, 204);
	}

	/**
	 * Règles de validation de la fiche ; titre et phase sont obligatoires à la
	 * déclaration, facultatifs mais non vides lors d'une modification.
	 *
	 * @param PenetrationTest $test Test de la tâche (phase et liens).
	 * @param string $presence `required` à la déclaration, `sometimes` à la modification.
	 * @return array<string, list<mixed>>
	 */
	private function rules(PenetrationTest $test, string $presence): array
	{
		return [
			'title' => [$presence, 'required', 'string', 'max:255'],
			'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
			'phase_id' => [$presence, 'required', 'string', 'max:26', $this->phaseOf($test)],
			'planned_start' => ['sometimes', 'nullable', 'date'],
			'planned_end' => ['sometimes', 'nullable', 'date'],
			'time_spent' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
			'result' => ['sometimes', 'nullable', Rule::enum(TaskResult::class)],
			'objective_ids' => ['sometimes', 'array', 'max:100', $this->ofTest(Objective::class, $test, 'objective')],
			'objective_ids.*' => ['string', 'distinct', 'max:26'],
			'scope_object_ids' => ['sometimes', 'array', 'max:200', $this->ofTest(ScopeObject::class, $test, 'scope_object')],
			'scope_object_ids.*' => ['string', 'distinct', 'max:26'],
			'vulnerability_ids' => ['sometimes', 'array', 'max:200', $this->ofTest(Vulnerability::class, $test, 'vulnerability')],
			'vulnerability_ids.*' => ['string', 'distinct', 'max:26'],
		];
	}

	/**
	 * Champs de la fiche parmi les données validées.
	 *
	 * @param array<string, mixed> $valid Données validées.
	 * @return array<string, mixed>
	 */
	private function fields(array $valid): array
	{
		return array_intersect_key($valid, array_flip(['title', 'description', 'phase_id', 'planned_start', 'planned_end', 'time_spent', 'result']));
	}

	/**
	 * Liens envoyés, par relation de la tâche ; une liste absente est inchangée.
	 *
	 * @param array<string, mixed> $valid Données validées.
	 * @return array<string, list<string>>
	 */
	private function links(array $valid): array
	{
		$links = [];
		foreach (['objective_ids' => 'objectives', 'scope_object_ids' => 'scopeObjects', 'vulnerability_ids' => 'vulnerabilities'] as $field => $relation) {
			if (array_key_exists($field, $valid)) {
				$links[$relation] = array_values(array_unique($valid[$field]));
			}
		}

		return $links;
	}

	/**
	 * Refuse une fin prévue antérieure au début prévu.
	 *
	 * @param mixed $start Début prévu (texte validé ou date).
	 * @param mixed $end Fin prévue (texte validé ou date).
	 * @return void
	 *
	 * @throws ValidationException
	 */
	private function checkPlannedDates(mixed $start, mixed $end): void
	{
		if ($start !== null && $end !== null && strtotime((string) $end) < strtotime((string) $start)) {
			throw ValidationException::withMessages(['planned_end' => __('validation.after_or_equal', [
				'attribute' => __('validation.attributes.planned_end'),
				'date' => __('validation.attributes.planned_start'),
			])]);
		}
	}

	/**
	 * Vrai si la phase est une phase active du test.
	 *
	 * @param PenetrationTest $test Test de la tâche.
	 * @param string $phaseId Identifiant de la phase.
	 * @return bool
	 */
	private function activePhase(PenetrationTest $test, string $phaseId): bool
	{
		return Phase::query()->whereKey($phaseId)->where('test_id', $test->id)->where('active', true)->exists();
	}

	/**
	 * Règle : la phase appartient au test et y est active.
	 *
	 * @param PenetrationTest $test Test de la tâche.
	 * @return Closure(string, mixed, Closure): void
	 */
	private function phaseOf(PenetrationTest $test): Closure
	{
		return function (string $attribute, mixed $value, Closure $fail) use ($test): void {
			if (! is_string($value) || ! Phase::query()->whereKey($value)->where('test_id', $test->id)->exists()) {
				$fail(__('validation.custom.phase_id.of_test'));
			} elseif (! $this->activePhase($test, $value)) {
				$fail(__('validation.custom.phase_id.inactive'));
			}
		};
	}

	/**
	 * Règle : chaque identifiant de la liste désigne une entité du test (lue à
	 * travers le filtre d'organisation : une entité étrangère est introuvable
	 * comme une inconnue).
	 *
	 * @param class-string<Model> $model Modèle lié (Objective, ScopeObject, Vulnerability).
	 * @param PenetrationTest $test Test de la tâche.
	 * @param string $kind Clé du message (`objective`, `scope_object`, `vulnerability`).
	 * @return Closure(string, mixed, Closure): void
	 */
	private function ofTest(string $model, PenetrationTest $test, string $kind): Closure
	{
		return function (string $attribute, mixed $value, Closure $fail) use ($model, $test, $kind): void {
			if (! is_array($value)) {
				return;
			}
			$ids = array_values(array_unique(array_filter($value, 'is_string')));
			if (count($ids) !== count($value) || $model::query()->whereKey($ids)->where('test_id', $test->id)->count() !== count($ids)) {
				$fail(__("validation.custom.task_links.{$kind}"));
			}
		};
	}

	/**
	 * Droits de l'utilisateur de la requête sur les tâches d'une organisation.
	 *
	 * @param Request $request Requête courante.
	 * @param string $tenantId Organisation du test.
	 * @return array{team: bool, manager: bool}
	 */
	private function rights(Request $request, string $tenantId): array
	{
		/** @var User $user */
		$user = $request->user();
		$role = $user->roleIn($tenantId);

		return [
			'team' => ScopeObjectPolicy::manages($user, $role),
			'manager' => PenetrationTestPolicy::manages($user, $role),
		];
	}

	/**
	 * Fiche complète d'une tâche : représentation et historique des statuts.
	 *
	 * @param Task $task Tâche à présenter.
	 * @param array{team: bool, manager: bool} $rights Droits de l'utilisateur.
	 * @return array<string, mixed>
	 */
	private function detail(Task $task, array $rights): array
	{
		$task->load([...self::RELATIONS, 'statusChanges.author:id,name']);

		return [
			...$this->present($task, $rights),
			'status_changes' => $task->statusChanges->map(fn (TaskStatusChange $change) => [
				'from' => $change->from_status?->value,
				'to' => $change->to_status->value,
				'author' => $change->author?->name,
				'comment' => $change->comment,
				'changed_at' => $this->date($change->created_at),
			])->all(),
		];
	}

	/**
	 * Représentation d'une tâche, avec ses liens et les statuts que
	 * l'utilisateur peut lui donner.
	 *
	 * @param Task $task Tâche, relations chargées.
	 * @param array{team: bool, manager: bool} $rights Droits de l'utilisateur.
	 * @return array<string, mixed>
	 */
	private function present(Task $task, array $rights): array
	{
		$transitions = $rights['team']
			? array_values(array_filter($task->status->transitions(), fn (TaskStatus $to) => $rights['manager'] || ! $task->status->needsProjectManager($to)))
			: [];

		return [
			'id' => $task->id,
			'test_id' => $task->test_id,
			'phase_id' => $task->phase_id,
			'number' => $task->number,
			'reference' => $task->reference(),
			'title' => $task->title,
			'description' => $task->description,
			'status' => $task->status->value,
			'status_reason' => $task->status_reason,
			'result' => $task->result?->value,
			'planned_start' => $this->date($task->planned_start),
			'planned_end' => $this->date($task->planned_end),
			'actual_start' => $this->date($task->actual_start),
			'actual_end' => $this->date($task->actual_end),
			'time_spent' => $task->time_spent,
			'assignees' => $task->assignees->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->all(),
			'objectives' => $task->objectives->map(fn (Objective $objective) => ['id' => $objective->id, 'reference' => $objective->reference(), 'title' => $objective->title])->all(),
			'scope_objects' => $task->scopeObjects->map(fn (ScopeObject $object) => ['id' => $object->id, 'type' => $object->type->value, 'label' => $object->label])->all(),
			'vulnerabilities' => $task->vulnerabilities->map(fn (Vulnerability $vulnerability) => ['id' => $vulnerability->id, 'reference' => $vulnerability->reference, 'title' => $vulnerability->title])->all(),
			'created_at' => $this->date($task->created_at),
			'updated_at' => $this->date($task->updated_at),
			'can_manage' => $task->status === TaskStatus::Verified ? $rights['manager'] : $rights['team'],
			'can_delete' => $rights['manager'],
			'transitions' => array_map(fn (TaskStatus $status) => $status->value, $transitions),
		];
	}

	/**
	 * Date au format ISO 8601 en UTC, ou null.
	 *
	 * @param CarbonInterface|null $date Date à formater.
	 * @return string|null
	 */
	private function date(?CarbonInterface $date): ?string
	{
		return $date?->toIso8601ZuluString();
	}
}
