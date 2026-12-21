<?php

namespace App\Models;

use App\Tenancy\TenantScope;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Organisation cliente, ou tenant (identite-5, 11.06, 14.01) : références
 * « Client » de 11.05.
 *
 * Le filtre global restreint toute lecture aux organisations de l'utilisateur
 * courant ; l'administrateur d'instance les voit toutes.
 *
 * @property string $id
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $presentation
 * @property bool $allow_executables Exécutables et charges acceptés dans la GED (13.08).
 * @property int $retention_months Durée de rétention des preuves après la fin d'un test (ged-chiffree-8).
 */
#[Fillable(['name', 'legal_name', 'presentation', 'allow_executables', 'retention_months'])]
class Tenant extends Model
{
	/** @use HasFactory<TenantFactory> */
	use HasFactory;
	use HasUlids;

	/**
	 * Valeurs par défaut, alignées sur celles de la base.
	 *
	 * @var array<string, mixed>
	 */
	protected $attributes = [
		'allow_executables' => false,
		'retention_months' => 24,
	];

	/**
	 * Restreint les lectures aux organisations accessibles (colonne `id`) et
	 * dote chaque nouvelle organisation du catalogue d'outils.
	 *
	 * @return void
	 */
	protected static function booted(): void
	{
		static::addGlobalScope(new TenantScope('id'));
		// Catalogue d'outils pré-rempli de chaque nouvelle organisation (deroulement-6).
		static::created(fn (self $tenant) => Tool::seedDefaults($tenant->id));
	}

	/**
	 * Membres de l'organisation, avec leur rôle.
	 *
	 * @return BelongsToMany<User, $this>
	 */
	public function users(): BelongsToMany
	{
		return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
	}

	/**
	 * Conversions des attributs.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'allow_executables' => 'boolean',
			'retention_months' => 'integer',
		];
	}
}
