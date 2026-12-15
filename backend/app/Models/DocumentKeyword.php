<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Mot-clé d'un document de la GED (ged-chiffree-8, 11.11), en clair et
 * recherchable ; rattaché à la première version, il vaut pour toutes.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $document_id
 * @property string $keyword
 */
#[Fillable(['keyword'])]
class DocumentKeyword extends Model
{
	use BelongsToTenant;
}
