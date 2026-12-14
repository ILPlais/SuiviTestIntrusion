<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Lien d'un document vers un objet métier du même test (ged-chiffree-3, 14.01) :
 * le test lui-même, une phase ou une vulnérabilité en V1.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property string $linkable_type
 * @property string $linkable_id
 */
#[Fillable(['linkable_type', 'linkable_id'])]
class DocumentLink extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Types d'objets rattachables en V1 et leur modèle.
	 *
	 * @var array<string, class-string<Model>>
	 */
	public const TYPES = [
		'test' => PenetrationTest::class,
		'phase' => Phase::class,
		'vulnerability' => Vulnerability::class,
	];
}
