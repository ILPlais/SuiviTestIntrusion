<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\ApiListQuery;
use App\Http\Controllers\Controller;
use App\Models\ChangeHistoryEntry;
use App\Models\PenetrationTest;
use App\Models\User;
use App\Policies\ScopeObjectPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Historique des modifications métier d'un test (deroulement-5, 11.08) :
 * `GET /tests/{test}/history`, du plus récent au plus ancien, filtrable par
 * entité (`filter[subject_type]`, `filter[subject_id]`).
 *
 * Lu par l'équipe (testeurs, chef de projet, administrateur d'instance), comme
 * les commentaires d'équipe : le client final n'y a pas accès (403). Le filtre
 * global rend un test d'une organisation étrangère introuvable (404). Les
 * valeurs sont déjà débarrassées des secrets à l'écriture.
 */
class ChangeHistoryController extends Controller
{
	/**
	 * Lignes de l'historique du test, paginées.
	 *
	 * @param Request $request Requête de liste (filtres, pagination).
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();
		abort_unless(ScopeObjectPolicy::manages($user, $user->roleIn($test->tenant_id)), 403);
		$request->validate(['filter.subject_type' => ['sometimes', Rule::in(ChangeHistoryEntry::SUBJECT_TYPES)]]);

		return ApiListQuery::make(
			$request,
			sortable: ['created_at'],
			filterable: ['subject_type', 'subject_id', 'field'],
			defaultSort: 'created_at',
		)->respond(
			ChangeHistoryEntry::query()->where('test_id', $test->id)->with('author:id,name'),
			fn (ChangeHistoryEntry $entry) => [
				'id' => $entry->id,
				'subject_type' => $entry->subject_type,
				'subject_id' => $entry->subject_id,
				'field' => $entry->field,
				'old_value' => $entry->old_value,
				'new_value' => $entry->new_value,
				'author' => $entry->author?->name,
				'changed_at' => $entry->created_at?->toIso8601ZuluString(),
			],
		);
	}
}
