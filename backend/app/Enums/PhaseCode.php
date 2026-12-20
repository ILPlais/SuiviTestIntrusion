<?php

namespace App\Enums;

/**
 * Phases d'un test d'intrusion (11.08, 14.01) : les cinq phases par défaut,
 * créées avec chaque test dans l'ordre de déclaration (defaults()), et le code
 * commun des phases ajoutées par le chef de projet (Custom, deroulement-1), qui
 * portent leur propre nom.
 */
enum PhaseCode: string
{
	/** Reconnaissance : collecte d'informations sur la cible. */
	case Reconnaissance = 'reconnaissance';

	/** Énumération : inventaire des services, comptes et versions. */
	case Enumeration = 'enumeration';

	/** Exploitation : mise en œuvre des vulnérabilités. */
	case Exploitation = 'exploitation';

	/** Post-exploitation : élévation de privilèges, mouvements latéraux. */
	case PostExploitation = 'post_exploitation';

	/** Nettoyage : retrait des traces et des outils déposés. */
	case Cleanup = 'cleanup';

	/** Phase ajoutée par le chef de projet ; son nom est dans `phases.name`. */
	case Custom = 'custom';

	/**
	 * Les cinq phases créées avec chaque test, dans l'ordre des onglets.
	 *
	 * @return list<self>
	 */
	public static function defaults(): array
	{
		return [self::Reconnaissance, self::Enumeration, self::Exploitation, self::PostExploitation, self::Cleanup];
	}
}
