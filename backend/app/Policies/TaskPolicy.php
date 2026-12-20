<?php

namespace App\Policies;

use App\Enums\TaskStatus;
use App\Models\PenetrationTest;
use App\Models\Task;
use App\Models\User;

/**
 * Droits sur les tâches d'un test (deroulement-1, 11.06, 11.08).
 *
 * La lecture n'a pas de règle propre : le filtre global ne laisse voir que les
 * tâches des tests des organisations de l'utilisateur. L'équipe (testeurs et
 * chef de projet de l'organisation, administrateur d'instance :
 * ScopeObjectPolicy::manages()) déclare les tâches, les tient et change leur
 * statut. Le chef de projet (PenetrationTestPolicy::manages()) seul vérifie une
 * tâche, rouvre ou modifie une tâche vérifiée, et supprime une tâche.
 */
class TaskPolicy
{
	/**
	 * Déclarer une tâche dans un test (déjà visible par l'utilisateur).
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
	 * Modifier la fiche d'une tâche ; une tâche vérifiée est figée, sauf pour
	 * le chef de projet.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Task $task Tâche visée.
	 * @return bool
	 */
	public function update(User $user, Task $task): bool
	{
		return $task->status === TaskStatus::Verified
			? $this->verify($user, $task)
			: ScopeObjectPolicy::manages($user, $user->roleIn($task->tenant_id));
	}

	/**
	 * Changer le statut d'une tâche ; les transitions réservées au chef de
	 * projet sont contrôlées par Task::changeStatus().
	 *
	 * @param User $user Utilisateur courant.
	 * @param Task $task Tâche visée.
	 * @return bool
	 */
	public function changeStatus(User $user, Task $task): bool
	{
		return ScopeObjectPolicy::manages($user, $user->roleIn($task->tenant_id));
	}

	/**
	 * Vérifier une tâche terminée, ou rouvrir une tâche vérifiée.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Task $task Tâche visée.
	 * @return bool
	 */
	public function verify(User $user, Task $task): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($task->tenant_id));
	}

	/**
	 * Supprimer une tâche ; son numéro n'est pas réattribué.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Task $task Tâche visée.
	 * @return bool
	 */
	public function delete(User $user, Task $task): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($task->tenant_id));
	}
}
