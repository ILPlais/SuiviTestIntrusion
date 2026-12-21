<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Objective;
use App\Models\PenetrationTest;
use App\Models\Task;
use App\Models\User;
use App\Policies\ScopeObjectPolicy;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Objectifs d'un test (engagement-6, 11.08 « Objectifs ») ; droits dans
 * ObjectivePolicy.
 *
 * Routes imbriquées « shallow » : la liste et la création passent par le test
 * (`/tests/{test}/objectives`), la fiche, la modification et la suppression par
 * l'objectif (`/objectives/{objective}`). Le filtre global des modèles rend un
 * test ou un objectif d'une organisation étrangère introuvable (404). Un test
 * compte peu d'objectifs : la liste est rendue en entier, sans pagination,
 * comme l'équipe du test.
 */
class ObjectiveController extends Controller
{
	/**
	 * Objectifs du test, dans l'ordre de leur numéro.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		$canManage = $this->canManage($request, $test->tenant_id);

		return new JsonResponse([
			'data' => $test->objectives()->get()->map(fn (Objective $objective) => $this->present($objective, $canManage))->all(),
		]);
	}

	/**
	 * Un objectif.
	 *
	 * @param Request $request Requête courante.
	 * @param Objective $objective Objectif résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, Objective $objective): JsonResponse
	{
		return new JsonResponse(['data' => $this->present($objective, $this->canManage($request, $objective->tenant_id))]);
	}

	/**
	 * Déclare un objectif, numéroté à la suite des précédents (équipe du test).
	 *
	 * @param Request $request Requête portant le titre et la description.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [Objective::class, $test]);

		$objective = Objective::declare($test, $request->validate($this->rules('required')));

		return new JsonResponse(['data' => $this->present($objective, true)], 201);
	}

	/**
	 * Modifie le titre ou la description ; le numéro ne change jamais.
	 *
	 * @param Request $request Requête portant les champs modifiés.
	 * @param Objective $objective Objectif résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, Objective $objective): JsonResponse
	{
		Gate::authorize('update', $objective);

		$objective->fill($request->validate($this->rules('sometimes')))->save();

		return new JsonResponse(['data' => $this->present($objective, true)]);
	}

	/**
	 * Supprime l'objectif ; son numéro n'est pas réattribué. Les tâches qui
	 * l'éprouvent perdent ce lien, et leur version avance (deroulement-2).
	 *
	 * @param Request $request Requête courante.
	 * @param Objective $objective Objectif résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroy(Request $request, Objective $objective): JsonResponse
	{
		Gate::authorize('delete', $objective);

		/** @var User $user */
		$user = $request->user();
		DB::transaction(function () use ($objective, $user): void {
			Task::markLinksLost('objectives', $objective->test_id, [$objective->id], $user);
			$objective->delete();
		}, 3);

		return new JsonResponse(null, 204);
	}

	/**
	 * Règles de validation ; le titre est obligatoire à la création, facultatif
	 * mais non vide lors d'une modification.
	 *
	 * @param string $presence `required` à la création, `sometimes` à la modification.
	 * @return array<string, list<string>>
	 */
	private function rules(string $presence): array
	{
		return [
			'title' => [$presence, 'required', 'string', 'max:255'],
			'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
		];
	}

	/**
	 * Vrai si l'utilisateur de la requête tient les objectifs de l'organisation
	 * (même règle que le périmètre).
	 *
	 * @param Request $request Requête courante.
	 * @param string $tenantId Organisation du test.
	 * @return bool
	 */
	private function canManage(Request $request, string $tenantId): bool
	{
		/** @var User $user */
		$user = $request->user();

		return ScopeObjectPolicy::manages($user, $user->roleIn($tenantId));
	}

	/**
	 * Représentation d'un objectif, avec sa référence et le droit de le modifier.
	 *
	 * @param Objective $objective Objectif à présenter.
	 * @param bool $canManage Vrai si l'utilisateur peut le modifier.
	 * @return array<string, mixed>
	 */
	private function present(Objective $objective, bool $canManage): array
	{
		return [
			'id' => $objective->id,
			'test_id' => $objective->test_id,
			'number' => $objective->number,
			'reference' => $objective->reference(),
			'title' => $objective->title,
			'description' => $objective->description,
			'created_at' => $this->date($objective->created_at),
			'updated_at' => $this->date($objective->updated_at),
			'can_manage' => $canManage,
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
