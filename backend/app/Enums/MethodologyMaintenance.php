<?php

namespace App\Enums;

/**
 * État de maintenance d'une méthodologie du catalogue (engagement-6, 11.13).
 *
 * L'interface alerte sur une méthodologie non maintenue et signale celles qui
 * ne sont plus révisées mais restent en vigueur.
 */
enum MethodologyMaintenance: string
{
	/** Active ou en vigueur : révisée ou publiée en continu. */
	case Active = 'active';

	/** Plus révisée, mais toujours en vigueur (ou révision annoncée jamais publiée). */
	case NotRevised = 'not_revised';

	/** Non maintenue : l'outil alerte à la sélection. */
	case Unmaintained = 'unmaintained';
}
