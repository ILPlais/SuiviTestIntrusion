<?php

namespace App\Policies;

use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Models\DocumentAccess;
use App\Models\PenetrationTest;
use App\Models\User;

/**
 * Droits sur les documents de la GED chiffrée (ged-chiffree-3, 11.11, 13.05).
 *
 * Seuls les membres de l'équipe du test (engagement-9) déposent : ils sont les
 * détenteurs des CEK. La liste des documents se lit par l'équipe et par ceux
 * qui dirigent le test ; tout autre compte de l'organisation (client final
 * compris) ne voit que les documents que lui ouvre une ACL (ged-chiffree-5).
 * Lire un document ne donne pas la clé : il faut encore une entrée dans le
 * trousseau (11.11, ET logique).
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
	 * Vrai si l'utilisateur voit tous les documents du test : membre de
	 * l'équipe, chef de projet de l'organisation ou administrateur.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public static function seesWholeTest(User $user, PenetrationTest $test): bool
	{
		return self::isTeamMember($user, $test) || PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Vrai si le compte a droit au document (équipe, direction du test ou ACL) :
	 * condition pour recevoir sa CEK.
	 *
	 * @param User $user Compte visé.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public static function entitled(User $user, Document $document): bool
	{
		/** @var PenetrationTest $test */
		$test = $document->test;

		return self::seesWholeTest($user, $test)
			|| DocumentAccess::query()->where('document_id', $document->id)->where('user_id', $user->id)->exists();
	}

	/**
	 * Lire la liste des documents d'un test : tout membre de l'organisation ; la
	 * liste se restreint aux documents ouverts par une ACL hors de l'équipe.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function viewAny(User $user, PenetrationTest $test): bool
	{
		return self::seesWholeTest($user, $test) || $user->roleIn($test->tenant_id) !== null;
	}

	/**
	 * Lire un document (métadonnées, blob chiffré, sa propre entrée de
	 * trousseau). Le blob reste illisible sans entrée de trousseau.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public function view(User $user, Document $document): bool
	{
		return $document->status === DocumentStatus::Ready && self::entitled($user, $document);
	}

	/**
	 * Accorder l'accès à un document (ACL, 11.11) : chef de projet de
	 * l'organisation ou administrateur.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public function grantAccess(User $user, Document $document): bool
	{
		return $document->status === DocumentStatus::Ready && PenetrationTestPolicy::manages($user, $user->roleIn($document->tenant_id));
	}

	/**
	 * Révoquer un accès ouvert par une ACL (ged-chiffree-6) : chef de projet de
	 * l'organisation, administrateur ou propriétaire du document (13.05).
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public function revoke(User $user, Document $document): bool
	{
		return $document->status === DocumentStatus::Ready
			&& ($document->owner_id === $user->id || PenetrationTestPolicy::manages($user, $user->roleIn($document->tenant_id)));
	}

	/**
	 * Transférer la propriété d'un document (ged-chiffree-9) : propriétaire,
	 * chef de projet de l'organisation ou administrateur.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public function transfer(User $user, Document $document): bool
	{
		return $this->revoke($user, $document);
	}

	/**
	 * Purger un document, rendu illisible ou non (ged-chiffree-9) : propriétaire,
	 * chef de projet de l'organisation ou administrateur.
	 *
	 * @param User $user Utilisateur courant.
	 * @param Document $document Document visé.
	 * @return bool
	 */
	public function purge(User $user, Document $document): bool
	{
		return $this->revoke($user, $document);
	}

	/**
	 * Suivre l'avancement des rechiffrements et des documents à détenteur
	 * unique d'un test (ged-chiffree-9) : chef de projet ou administrateur.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	public function supervise(User $user, PenetrationTest $test): bool
	{
		return PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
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
