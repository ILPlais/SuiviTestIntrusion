<?php

namespace App\Models;

use App\Enums\PhaseCode;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Phase d'un test d'intrusion (11.08, 14.01) : les cinq phases par défaut sont
 * créées avec le test par PenetrationTest::open() ; le chef de projet les
 * désactive ou en ajoute d'autres (deroulement-1, addCustom()). Tâches,
 * exécutions d'outils et vulnérabilités s'y rattachent.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property PhaseCode $code
 * @property int $position Rang dans le test (ordre des onglets), unique dans le test.
 * @property string|null $name Nom d'une phase ajoutée ; nul pour une phase par défaut.
 * @property bool $active Faux pour une phase masquée du déroulement.
 */
#[Fillable(['code', 'position', 'name', 'active'])]
class Phase extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Ajoute une phase au test, après les autres. La ligne du test est relue
	 * verrouillée : deux ajouts simultanés ne visent pas la même position
	 * (l'index unique reste le dernier garde-fou) ; SQLite, qui ignore ce
	 * verrou, rejoue la transaction (voir Objective::declare()).
	 *
	 * @param PenetrationTest $test Test de la phase.
	 * @param string $name Nom de la phase.
	 * @return self
	 */
	public static function addCustom(PenetrationTest $test, string $name): self
	{
		return DB::transaction(function () use ($test, $name): self {
			PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			$position = (int) self::query()->where('test_id', $test->id)->max('position') + 1;

			$phase = new self(['code' => PhaseCode::Custom, 'position' => $position, 'name' => $name, 'active' => true]);
			$phase->tenant_id = $test->tenant_id;
			$phase->test_id = $test->id;
			$phase->save();

			return $phase;
		}, 3);
	}

	/**
	 * Vrai pour une phase ajoutée par le chef de projet.
	 *
	 * @return bool
	 */
	public function isCustom(): bool
	{
		return $this->code === PhaseCode::Custom;
	}

	/**
	 * Test auquel la phase appartient.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Tâches de la phase.
	 *
	 * @return HasMany<Task, $this>
	 */
	public function tasks(): HasMany
	{
		return $this->hasMany(Task::class);
	}

	/**
	 * Vulnérabilités rattachées à la phase.
	 *
	 * @return HasMany<Vulnerability, $this>
	 */
	public function vulnerabilities(): HasMany
	{
		return $this->hasMany(Vulnerability::class);
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'code' => PhaseCode::class,
			'position' => 'integer',
			'active' => 'boolean',
		];
	}
}
