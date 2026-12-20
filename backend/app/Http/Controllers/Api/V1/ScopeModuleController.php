<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ScopeModule;
use App\Enums\ScopeObjectType;
use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\ScopeObject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sous-modules du périmètre activés pour un test (engagement-7, 11.07).
 *
 * Le réseau est toujours actif ; les applications et les ressources cloud et SaaS
 * s'activent test par test. Les réponses au questionnaire d'engagement les
 * proposent, le chef de projet confirme : l'écriture suit donc le droit de
 * modifier la fiche du test (chef de projet, administrateur d'instance). Les
 * sous-modules physiques, radio et ingénierie sociale viendront en V2
 * (engagement-5) et sont refusés d'ici là.
 */
class ScopeModuleController extends Controller
{
	/**
	 * Sous-modules activables en V1.
	 *
	 * @var list<ScopeModule>
	 */
	private const ACTIVABLE = [ScopeModule::Applications, ScopeModule::Cloud];

	/**
	 * Remplace la liste des sous-modules activés. Un sous-module qui contient des
	 * objets ne peut pas être désactivé : ses objets resteraient invisibles.
	 *
	 * @param Request $request Requête portant `modules` (liste, éventuellement vide).
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('update', $test);

		$values = array_map(fn (ScopeModule $module) => $module->value, self::ACTIVABLE);
		$valid = $request->validate([
			'modules' => ['present', 'array', 'max:'.count($values)],
			'modules.*' => ['distinct', 'string', Rule::in($values)],
		]);
		/** @var list<string> $modules */
		$modules = array_values($valid['modules']);

		// Verrou de la ligne du test : une déclaration simultanée d'application ou de
		// ressource cloud (ScopeObjectController::store, même verrou) ne peut pas
		// glisser un objet dans un sous-module en cours de désactivation.
		$saved = DB::transaction(function () use ($test, $values, $modules): array {
			$locked = PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			foreach (ScopeObjectType::cases() as $type) {
				$module = $type->module();
				if (! in_array($module, self::ACTIVABLE, true) || in_array($module->value, $modules, true)) {
					continue;
				}
				if (ScopeObject::query()->where('test_id', $locked->id)->where('type', $type->value)->exists()) {
					throw ValidationException::withMessages(['modules' => [__('validation.custom.modules.in_use')]]);
				}
			}

			// Ordre fixe (celui de l'énumération) : la réponse ne dépend pas de la saisie.
			$locked->scope_modules = array_values(array_intersect($values, $modules));
			$locked->save();

			return $locked->scope_modules;
		}, 3);

		return new JsonResponse(['data' => ['modules' => $saved]]);
	}
}
