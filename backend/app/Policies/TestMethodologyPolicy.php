<?php

namespace App\Policies;

use App\Models\PenetrationTest;
use App\Models\TestMethodology;
use App\Models\User;

/**
 * Droits sur les méthodologies déclarées par un test (engagement-6, 11.13).
 *
 * Lecture pour tous les membres de l'organisation (filtre global) ; l'équipe du
 * test (testeurs, chef de projet, administrateur d'instance) choisit les
 * méthodologies et tient la correspondance des phases, comme le périmètre.
 */
class TestMethodologyPolicy
{
	/**
	 * Déclarer une méthodologie dans un test (déjà visible par l'utilisateur).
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
	 * Modifier une méthodologie (version, date, correspondance des phases).
	 *
	 * @param User $user Utilisateur courant.
	 * @param TestMethodology $methodology Méthodologie visée.
	 * @return bool
	 */
	public function update(User $user, TestMethodology $methodology): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($methodology->tenant_id));
	}

	/**
	 * Retirer une méthodologie du test.
	 *
	 * @param User $user Utilisateur courant.
	 * @param TestMethodology $methodology Méthodologie visée.
	 * @return bool
	 */
	public function delete(User $user, TestMethodology $methodology): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($methodology->tenant_id));
	}
}
