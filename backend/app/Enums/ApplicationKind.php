<?php

namespace App\Enums;

/**
 * Type d'une application du périmètre (engagement-7, 11.07).
 */
enum ApplicationKind: string
{
	/** Application web : URL. */
	case Web = 'web';

	/** API : URL de base. */
	case Api = 'api';

	/** Application mobile : identifiant de paquet, plateformes. */
	case Mobile = 'mobile';
}
