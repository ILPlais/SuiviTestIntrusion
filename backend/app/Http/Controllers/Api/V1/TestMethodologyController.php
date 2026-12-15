<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MethodologyCode;
use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\TestMethodology;
use App\Models\User;
use App\Policies\ScopeObjectPolicy;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Méthodologies d'un test et leur catalogue (engagement-6, 11.13) ; droits dans
 * TestMethodologyPolicy.
 *
 * - `GET /methodologies` : catalogue, avec version, date, lien, état de
 *   maintenance et correspondance par défaut des phases ;
 * - `GET|POST /tests/{test}/methodologies` : méthodologies déclarées par le test ;
 * - `PATCH|DELETE /test-methodologies/{methodology}` : version, date, libellé
 *   (« Autre »), correspondance des phases ; retrait.
 *
 * Une entrée du catalogue n'est déclarée qu'une fois par test ; « Autre » peut
 * l'être plusieurs fois, sous des libellés différents. Chaque méthodologie est
 * présentée avec l'état de maintenance du catalogue, qui fonde l'alerte de
 * l'interface sur une méthodologie non maintenue.
 */
class TestMethodologyController extends Controller
{
	/**
	 * Catalogue des méthodologies proposées.
	 *
	 * @return JsonResponse
	 */
	public function catalog(): JsonResponse
	{
		return new JsonResponse([
			'data' => array_map(fn (MethodologyCode $code) => $code->toCatalogEntry(), MethodologyCode::cases()),
		]);
	}

	/**
	 * Méthodologies déclarées par le test, dans l'ordre de leur déclaration.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		$canManage = $this->canManage($request, $test->tenant_id);
		$methodologies = $test->methodologies()->orderBy('created_at')->orderBy('id')->get();

		return new JsonResponse([
			'data' => $methodologies->map(fn (TestMethodology $methodology) => $this->present($methodology, $canManage))->all(),
		]);
	}

	/**
	 * Déclare une méthodologie du catalogue, ou « Autre » avec son libellé.
	 *
	 * @param Request $request Requête portant le code, et pour « Autre » le libellé.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [TestMethodology::class, $test]);

		$valid = $request->validate([
			'code' => ['required', Rule::enum(MethodologyCode::class)],
			'name' => ['exclude_unless:code,other', 'required', 'string', 'max:255'],
			'version' => ['sometimes', 'nullable', 'string', 'max:64'],
			'published' => ['sometimes', 'nullable', 'string', 'max:64'],
		]);
		$code = MethodologyCode::from($valid['code']);
		$test->loadMissing('phases');

		// Ligne du test verrouillée : deux déclarations simultanées de la même
		// entrée du catalogue s'enchaînent, la seconde est refusée. Sous SQLite, qui
		// ignore ce verrou, la transaction refusée (« database is locked ») est rejouée.
		$methodology = DB::transaction(function () use ($test, $code, $valid): TestMethodology {
			PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			if ($code !== MethodologyCode::Other && $test->methodologies()->where('code', $code->value)->exists()) {
				throw ValidationException::withMessages(['code' => [__('validation.custom.code.methodology_taken')]]);
			}

			return TestMethodology::declare($test, $code, $valid);
		}, 3);

		return new JsonResponse(['data' => $this->present($methodology, true)], 201);
	}

	/**
	 * Modifie la version, la date, le libellé d'une méthodologie « Autre » ou la
	 * correspondance des phases. Une correspondance envoyée remplace la
	 * précédente ; un libellé vide retire la phase de la correspondance.
	 *
	 * @param Request $request Requête portant les champs modifiés.
	 * @param TestMethodology $testMethodology Méthodologie résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, TestMethodology $testMethodology): JsonResponse
	{
		Gate::authorize('update', $testMethodology);

		$valid = $request->validate([
			'name' => $testMethodology->code === MethodologyCode::Other
				? ['sometimes', 'required', 'string', 'max:255']
				: ['prohibited'],
			'version' => ['sometimes', 'nullable', 'string', 'max:64'],
			'published' => ['sometimes', 'nullable', 'string', 'max:64'],
			'phase_mapping' => ['sometimes', 'nullable', 'array', $this->phasesOf($testMethodology)],
			'phase_mapping.*' => ['nullable', 'string', 'max:255'],
		]);

		if (array_key_exists('phase_mapping', $valid)) {
			$mapping = array_filter($valid['phase_mapping'] ?? [], fn (?string $label) => $label !== null && trim($label) !== '');
			$valid['phase_mapping'] = $mapping === [] ? null : array_map('trim', $mapping);
		}

		$testMethodology->fill($valid)->save();

		return new JsonResponse(['data' => $this->present($testMethodology, true)]);
	}

	/**
	 * Retire la méthodologie du test.
	 *
	 * @param TestMethodology $testMethodology Méthodologie résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroy(TestMethodology $testMethodology): JsonResponse
	{
		Gate::authorize('delete', $testMethodology);

		$testMethodology->delete();

		return new JsonResponse(null, 204);
	}

	/**
	 * Règle : chaque clé de la correspondance est l'identifiant d'une phase du
	 * test de la méthodologie.
	 *
	 * @param TestMethodology $methodology Méthodologie modifiée.
	 * @return Closure(string, mixed, Closure): void
	 */
	private function phasesOf(TestMethodology $methodology): Closure
	{
		return function (string $attribute, mixed $value, Closure $fail) use ($methodology): void {
			if (! is_array($value) || $value === []) {
				return;
			}

			/** @var PenetrationTest $test */
			$test = $methodology->test()->firstOrFail();
			$phases = $test->phases()->pluck('id')->all();

			foreach (array_keys($value) as $phase) {
				if (! in_array((string) $phase, $phases, true)) {
					$fail(__('validation.custom.phase_mapping.unknown_phase'));

					return;
				}
			}
		};
	}

	/**
	 * Vrai si l'utilisateur de la requête tient les méthodologies de l'organisation.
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
	 * Représentation d'une méthodologie : champs recopiés, lien et état de
	 * maintenance du catalogue, correspondance des phases (objet JSON, même vide).
	 *
	 * @param TestMethodology $methodology Méthodologie à présenter.
	 * @param bool $canManage Vrai si l'utilisateur peut la modifier.
	 * @return array<string, mixed>
	 */
	private function present(TestMethodology $methodology, bool $canManage): array
	{
		return [
			'id' => $methodology->id,
			'test_id' => $methodology->test_id,
			'code' => $methodology->code->value,
			'name' => $methodology->name,
			'version' => $methodology->version,
			'published' => $methodology->published,
			'url' => $methodology->code->url(),
			'maintenance' => $methodology->code->maintenance()?->value,
			'phase_mapping' => (object) ($methodology->phase_mapping ?? []),
			'created_at' => $this->date($methodology->created_at),
			'updated_at' => $this->date($methodology->updated_at),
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
