<?php

namespace App\Enums;

/**
 * Sous-module du périmètre qu'une réponse du questionnaire peut suggérer
 * (engagement-3, bandeau indicatif : aucune activation n'est enregistrée).
 * Réseau : engagement-4 ; applications, cloud et SaaS : engagement-7 ; sites
 * physiques, radio, ingénierie sociale : engagement-5 (V2).
 */
enum ScopeModule: string
{
	/** Machines, services et comptes (engagement-4). */
	case Network = 'network';

	/** Applications web, API et mobiles (engagement-7). */
	case Applications = 'applications';

	/** Ressources cloud et SaaS (engagement-7). */
	case Cloud = 'cloud';

	/** Sites physiques (engagement-5, V2). */
	case Physical = 'physical';

	/** Wi-Fi, Bluetooth, RFID (engagement-5, V2). */
	case Radio = 'radio';

	/** Cibles d'ingénierie sociale (engagement-5, V2). */
	case Social = 'social';
}
