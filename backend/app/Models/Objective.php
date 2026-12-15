<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Objectif d'un test d'intrusion (engagement-6, 11.08 « Objectifs »), table
 * `objectives`.
 *
 * Numéroté dans son test (O-1, O-2…) à sa création, par declare() ; un numéro
 * n'est jamais réattribué, même après une suppression, pour que les références
 * citées dans les échanges et le rapport restent stables. Les tâches s'y
 * lieront (deroulement-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int $number
 * @property string $title
 * @property string|null $description
 */
#[Fillable(['title', 'description'])]
class Objective extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Déclare un objectif dans un test, avec le numéro qui suit le dernier
	 * attribué (`tests.last_objective_number`). La ligne du test est relue
	 * verrouillée (MySQL, PostgreSQL, SQL Server) : deux créations simultanées
	 * s'enchaînent au lieu de viser le même numéro. SQLite ignore ce verrou et
	 * refuse la seconde écriture (« database is locked ») : la transaction est
	 * alors rejouée, jusqu'à trois fois. L'index unique reste le dernier garde-fou.
	 *
	 * @param PenetrationTest $test Test de l'objectif.
	 * @param array<string, mixed> $data Titre et description validés.
	 * @return self
	 */
	public static function declare(PenetrationTest $test, array $data): self
	{
		return DB::transaction(function () use ($test, $data): self {
			/** @var PenetrationTest $locked */
			$locked = PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			$number = (int) $locked->last_objective_number + 1;
			// Requête de base (toBase) : le compteur ne change pas la date de modification du test.
			PenetrationTest::query()->whereKey($test->id)->toBase()->update(['last_objective_number' => $number]);

			$objective = new self($data);
			$objective->tenant_id = $test->tenant_id;
			$objective->test_id = $test->id;
			$objective->number = $number;
			$objective->save();

			return $objective;
		}, 3);
	}

	/**
	 * Référence affichée de l'objectif (« O-3 »).
	 *
	 * @return string
	 */
	public function reference(): string
	{
		return 'O-'.$this->number;
	}

	/**
	 * Test de l'objectif.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'number' => 'integer',
		];
	}
}
