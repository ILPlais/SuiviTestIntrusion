<?php

namespace App\Models;

use App\Enums\CloudProvider;
use App\Enums\CloudResourceKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Détail d'une ressource cloud ou SaaS du périmètre (engagement-7, 11.07,
 * 14.01), table `scope_cloud_resources`, avec l'autorisation du fournisseur ou
 * de l'éditeur (référence et date) exigée avant le passage du test en cours.
 *
 * Sans `tenant_id` : la ligne ne se lit qu'à travers son ScopeObject, filtré par
 * organisation. Ne jamais l'interroger directement depuis une route.
 *
 * @property string $scope_object_id
 * @property CloudProvider $provider
 * @property CloudResourceKind $kind
 * @property string $identifier
 * @property string|null $regions
 * @property string|null $services_included
 * @property string|null $services_excluded
 * @property string|null $access
 * @property string|null $authorization_reference
 * @property CarbonImmutable|null $authorization_date
 * @property string|null $cost_constraints
 */
#[Fillable(['provider', 'kind', 'identifier', 'regions', 'services_included', 'services_excluded', 'access', 'authorization_reference', 'authorization_date', 'cost_constraints'])]
class ScopeCloudResource extends Model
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
	 * Vrai si l'autorisation du fournisseur est tracée : référence et date.
	 *
	 * @return bool
	 */
	public function isAuthorized(): bool
	{
		return $this->authorization_reference !== null && trim($this->authorization_reference) !== '' && $this->authorization_date !== null;
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'provider' => CloudProvider::class,
			'kind' => CloudResourceKind::class,
			'authorization_date' => 'immutable_date',
		];
	}
}
