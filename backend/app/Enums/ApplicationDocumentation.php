<?php

namespace App\Enums;

/**
 * Documentation fournie avec une application du périmètre (engagement-7, 11.07).
 * Les fichiers eux-mêmes, s'ils sont confidentiels, vont dans la GED chiffrée.
 */
enum ApplicationDocumentation: string
{
	/** Description OpenAPI (Swagger). */
	case OpenApi = 'openapi';

	/** Schéma GraphQL. */
	case GraphQl = 'graphql';

	/** Collection Postman. */
	case Postman = 'postman';

	/** Code source. */
	case SourceCode = 'source_code';
}
