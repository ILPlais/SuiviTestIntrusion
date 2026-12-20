<?php

namespace App\Enums;

/**
 * Fournisseur d'une ressource cloud ou SaaS du périmètre (engagement-7, 11.07).
 */
enum CloudProvider: string
{
	/** Amazon Web Services. */
	case Aws = 'aws';

	/** Microsoft Azure. */
	case Azure = 'azure';

	/** Google Cloud Platform. */
	case Gcp = 'gcp';

	/** Éditeur d'un service SaaS. */
	case Saas = 'saas';

	/** Autre fournisseur. */
	case Other = 'other';
}
