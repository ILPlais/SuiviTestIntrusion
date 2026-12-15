<?php

namespace App\Enums;

/**
 * Environnement d'une application du périmètre (engagement-7, 11.07).
 */
enum ApplicationEnvironment: string
{
	/** Production. */
	case Production = 'production';

	/** Préproduction. */
	case Staging = 'staging';

	/** Recette. */
	case Testing = 'testing';
}
