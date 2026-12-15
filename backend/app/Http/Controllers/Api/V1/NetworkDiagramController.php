<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\ScopeObject;
use App\Models\User;
use App\Policies\ScopeObjectPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Diagramme du réseau d'un test (engagement-6, 11.07 « Réseau »).
 *
 * Le serveur conserve la source Mermaid telle qu'elle est saisie et ne
 * l'interprète jamais : le rendu a lieu dans le navigateur, en
 * `securityLevel: 'strict'`, et le SVG passe par le module de rendu et
 * DOMPurify (13.04). La génération initiale depuis les machines déclarées est
 * faite par la SPA, qui connaît déjà le périmètre. Le diagramme fait partie du
 * périmètre : lecture pour tous les membres de l'organisation, écriture par
 * l'équipe qui tient le périmètre (ScopeObjectPolicy).
 */
class NetworkDiagramController extends Controller
{
	/**
	 * Taille maximale de la source, en caractères : large pour un réseau de
	 * plusieurs centaines de machines, bornée pour le rendu dans le navigateur.
	 *
	 * @var int
	 */
	private const MAX_LENGTH = 50000;

	/**
	 * Source du diagramme (null tant qu'aucun diagramme n'est enregistré).
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, PenetrationTest $test): JsonResponse
	{
		return $this->response($request, $test);
	}

	/**
	 * Enregistre la source du diagramme ; une source vide efface le diagramme.
	 *
	 * @param Request $request Requête portant la source Mermaid.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [ScopeObject::class, $test]);

		$valid = $request->validate([
			'source' => ['present', 'nullable', 'string', 'max:'.self::MAX_LENGTH],
		]);

		$source = $valid['source'];
		$test->forceFill(['network_diagram' => is_string($source) && trim($source) !== '' ? $source : null])->save();

		return $this->response($request, $test);
	}

	/**
	 * Réponse commune : source et droit de la modifier.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test du diagramme.
	 * @return JsonResponse
	 */
	private function response(Request $request, PenetrationTest $test): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();

		return new JsonResponse(['data' => [
			'source' => $test->network_diagram,
			'can_manage' => ScopeObjectPolicy::manages($user, $user->roleIn($test->tenant_id)),
		]]);
	}
}
