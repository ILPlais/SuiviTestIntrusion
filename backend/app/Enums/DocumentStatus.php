<?php

namespace App\Enums;

/**
 * État d'un document de la GED (ged-chiffree-3).
 */
enum DocumentStatus: string
{
	/** Session de téléversement ouverte : parties en cours de réception, document invisible. */
	case Uploading = 'uploading';

	/** Blob complet, taille et hash vérifiés : document visible. */
	case Ready = 'ready';
}
