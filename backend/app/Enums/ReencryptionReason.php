<?php

namespace App\Enums;

/**
 * Raison d'une demande de rechiffrement (ged-chiffree-9, 13.05) : départ d'un
 * détenteur, ou révocation forte dont le rechiffrement reste à faire.
 */
enum ReencryptionReason: string
{
	/** Compte supprimé : toutes ses entrées de trousseau sont retirées. */
	case Deleted = 'deleted';

	/** Compte désactivé à la suite d'un incident (compte compromis). */
	case Incident = 'incident';

	/** Membre retiré de l'équipe du test. */
	case Unassigned = 'unassigned';

	/** Compte retiré de l'organisation du test. */
	case TenantRemoved = 'tenant_removed';

	/** Révocation forte d'un accès : rechiffrement à faire ou à relancer (ged-chiffree-6). */
	case Revocation = 'revocation';
}
