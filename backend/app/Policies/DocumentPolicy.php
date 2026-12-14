<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\PenetrationTest;
use App\Models\User;

/**
 * Droits sur les documents de la GED chiffrée (ged-chiffree-3, 11.11, 13.05).
 *
 * Seuls les membres de l'équipe du test (engagement-9) déposent : ils sont les
 * détenteurs des CEK. La liste des documents se lit par l'équipe et par ceux
 * qui dirigent le test ; le client final n'y accède que par une ACL
 * (ged-chiffree-5). Lire la liste ne donne pas la clé : il faut encore une
 * entrée dans le trousseau (11.11, ET logique).
 */
class DocumentPolicy
{
	/**
	 * Vrai si l'utilisateur est membre de l'équipe du test.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public static function isTeamMember(User $user, PenetrationTest $test): bool
	{
		return $test->members()->where('user_id', $user->id)->exists();
	}

	/**
	 * Lire la liste des documents d'un test.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function viewAny(User $user, PenetrationTest $test): bool
	{
		return self::isTeamMember($user, $test) || PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Déposer une preuve dans un test : membre de l'équipe.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function create(User $user, PenetrationTest $test): bool
	{
		return self::isTeamMember($user, $test);
	}

	/**
	 * Poursuivre, finaliser ou abandonner un téléversement : son auteur seul.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document en cours de dépôt.
	 * @return bool
	 */
	public function upload(User $user, Document $document): bool
	{
		return $document->created_by === $user->id;
	}
}
