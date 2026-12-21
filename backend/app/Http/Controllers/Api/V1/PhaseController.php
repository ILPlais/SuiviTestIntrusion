<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\User;
use App\Policies\PenetrationTestPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Phases d'un test (deroulement-1, 11.08 « Phases ») ; droits dans PhasePolicy.
 *
 * Les cinq phases par défaut naissent avec le test ; le chef de projet en
 * ajoute (nom libre), renomme celles qu'il a ajoutées et désactive celles dont
 * le test n'a pas besoin. Une phase qui contient des tâches ou des
 * vulnérabilités reste active : la désactiver les masquerait. La liste porte,
 * pour les onglets du déroulement, le nombre de tâches et celui des tâches
 * achevées (Terminées ou Vérifiées).
 */
class PhaseController extends Controller
{
	/**
	 * Phases du test, dans l'ordre, actives ou non, avec leurs compteurs.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		$canManage = $this->canManage($request, $test->tenant_id);
		$phases = $test->phases()
			->withCount(['tasks', 'tasks as closed_tasks_count' => fn (Builder $query) => $query->whereIn('status', [TaskStatus::Done->value, TaskStatus::Verified->value])])
			->get();

		return new JsonResponse([
			'data' => $phases->map(fn (Phase $phase) => $this->present($phase, $canManage))->all(),
		]);
	}

	/**
	 * Ajoute une phase au test, après les autres (chef de projet).
	 *
	 * @param Request $request Requête portant le nom de la phase.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [Phase::class, $test]);

		$valid = $request->validate(['name' => ['required', 'string', 'max:100']]);
		$phase = Phase::addCustom($test, trim($valid['name']));
		$phase->setAttribute('tasks_count', 0);
		$phase->setAttribute('closed_tasks_count', 0);

		return new JsonResponse(['data' => $this->present($phase, true)], 201);
	}

	/**
	 * Renomme une phase ajoutée, ou active ou désactive une phase. La ligne du
	 * test est verrouillée, comme lors de la déclaration d'une tâche
	 * (Task::declare()) : une tâche ne peut pas naître dans une phase pendant
	 * qu'on la désactive.
	 *
	 * @param Request $request Requête portant le nom ou l'activation.
	 * @param Phase $phase Phase résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, Phase $phase): JsonResponse
	{
		Gate::authorize('update', $phase);

		$valid = $request->validate([
			'name' => ['sometimes', 'required', 'string', 'max:100'],
			'active' => ['sometimes', 'boolean'],
		]);
		if (array_key_exists('name', $valid) && ! $phase->isCustom()) {
			throw ValidationException::withMessages(['name' => __('validation.custom.phase.default_name')]);
		}

		// La règle `boolean` accepte aussi 0 et "0" : converti avant toute comparaison.
		$active = array_key_exists('active', $valid) ? (bool) $valid['active'] : null;

		$phase = DB::transaction(function () use ($phase, $valid, $active): Phase {
			PenetrationTest::query()->whereKey($phase->test_id)->lockForUpdate()->firstOrFail();
			/** @var Phase $locked */
			$locked = Phase::query()->whereKey($phase->id)->firstOrFail();
			if ($active === false && ($locked->tasks()->exists() || $locked->vulnerabilities()->exists())) {
				throw ValidationException::withMessages(['active' => __('validation.custom.phase.in_use')]);
			}
			if (array_key_exists('name', $valid)) {
				$locked->name = trim($valid['name']);
			}
			if ($active !== null) {
				$locked->active = $active;
			}
			$locked->save();

			return $locked;
		}, 3);
		$phase->loadCount(['tasks', 'tasks as closed_tasks_count' => fn (Builder $query) => $query->whereIn('status', [TaskStatus::Done->value, TaskStatus::Verified->value])]);

		return new JsonResponse(['data' => $this->present($phase, true)]);
	}

	/**
	 * Vrai si l'utilisateur de la requête est chef de projet de l'organisation.
	 *
	 * @param Request $request Requête courante.
	 * @param string $tenantId Organisation du test.
	 * @return bool
	 */
	private function canManage(Request $request, string $tenantId): bool
	{
		/** @var User $user */
		$user = $request->user();

		return PenetrationTestPolicy::manages($user, $user->roleIn($tenantId));
	}

	/**
	 * Représentation d'une phase avec ses compteurs de tâches.
	 *
	 * @param Phase $phase Phase, compteurs chargés.
	 * @param bool $canManage Vrai si l'utilisateur peut la modifier.
	 * @return array<string, mixed>
	 */
	private function present(Phase $phase, bool $canManage): array
	{
		return [
			'id' => $phase->id,
			'code' => $phase->code->value,
			'name' => $phase->name,
			'position' => $phase->position,
			'active' => $phase->active,
			'task_count' => (int) $phase->getAttribute('tasks_count'),
			'closed_task_count' => (int) $phase->getAttribute('closed_tasks_count'),
			'can_manage' => $canManage,
		];
	}
}
