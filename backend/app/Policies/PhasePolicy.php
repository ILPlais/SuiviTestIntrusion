<?php

namespace App\Policies;

use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\User;

/**
 * Droits sur les phases d'un test (deroulement-1, 11.08).
 *
 * La lecture n'a pas de règle propre : le filtre global ne laisse voir que les
 * phases des tests des organisations de l'utilisateur. Le chef de projet
 * découpe le test : il ajoute, renomme et désactive les phases
 * (PenetrationTestPolicy::manages()).
 */
class PhasePolicy
{
	/**
	 * Ajouter une phase à un test (déjà visible par l'utilisateur).
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function create(User $user, PenetrationTest $test): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Renommer ou désactiver une phase.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Phase $phase Phase visée.
	 * @return bool
	 */
	public function update(User $user, Phase $phase): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($phase->tenant_id));
	}
}
