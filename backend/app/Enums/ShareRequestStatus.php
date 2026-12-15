<?php

namespace App\Enums;

/**
 * État d'une demande de partage de CEK (ged-chiffree-5).
 */
enum ShareRequestStatus: string
{
	/** En attente qu'un détenteur la confirme dans son navigateur. */
	case Pending = 'pending';

	/** Le bénéficiaire détient toutes les CEK demandées. */
	case Done = 'done';
}
