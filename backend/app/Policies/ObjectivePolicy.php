<?php

namespace App\Policies;

use App\Models\Objective;
use App\Models\PenetrationTest;
use App\Models\User;

/**
 * Droits sur les objectifs d'un test (engagement-6, 11.06, 11.08).
 *
 * La lecture n'a pas de règle propre : le filtre global ne laisse voir que les
 * objectifs des tests des organisations de l'utilisateur, client final compris.
 * L'équipe déclare et tient les objectifs, comme le périmètre : testeurs et chef
 * de projet de l'organisation, et administrateur d'instance
 * (ScopeObjectPolicy::manages()).
 */
class ObjectivePolicy
{
	/**
	 * Déclarer un objectif dans un test (déjà visible par l'utilisateur).
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function create(User $user, PenetrationTest $test): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Modifier un objectif.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Objective $objective Objectif visé.
	 * @return bool
	 */
	public function update(User $user, Objective $objective): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($objective->tenant_id));
	}

	/**
	 * Supprimer un objectif.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Objective $objective Objectif visé.
	 * @return bool
	 */
	public function delete(User $user, Objective $objective): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($objective->tenant_id));
	}
}
