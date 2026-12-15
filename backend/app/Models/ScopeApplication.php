<?php

namespace App\Models;

use App\Enums\ApplicationEnvironment;
use App\Enums\ApplicationKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Détail d'une application du périmètre (engagement-7, 11.07, 14.01), table
 * `scope_applications`. Son hébergement (machine ou ressource cloud) est le
 * parent de son ScopeObject ; ses comptes de test sont des objets `account`
 * dont elle est le parent.
 *
 * Sans `tenant_id` : la ligne ne se lit qu'à travers son ScopeObject, filtré par
 * organisation. Ne jamais l'interroger directement depuis une route.
 *
 * @property string $scope_object_id
 * @property ApplicationKind $kind
 * @property string $locator
 * @property string|null $version
 * @property ApplicationEnvironment|null $environment
 * @property string|null $platforms
 * @property list<string>|null $documentation
 * @property string|null $excluded_functions
 */
#[Fillable(['kind', 'locator', 'version', 'environment', 'platforms', 'documentation', 'excluded_functions'])]
class ScopeApplication extends Model
{
	/**
	 * Clé primaire : l'identifiant de l'objet du périmètre.
	 *
	 * @var string
	 */
	protected $primaryKey = 'scope_object_id';

	/**
	 * Clé fournie par l'objet, pas auto-incrémentée.
	 *
	 * @var bool
	 */
	public $incrementing = false;

	/**
	 * Type de la clé (ULID).
	 *
	 * @var string
	 */
	protected $keyType = 'string';

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'kind' => ApplicationKind::class,
			'environment' => ApplicationEnvironment::class,
			'documentation' => 'array',
		];
	}
}
