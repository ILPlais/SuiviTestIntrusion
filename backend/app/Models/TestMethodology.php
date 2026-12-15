<?php

namespace App\Models;

use App\Enums\MethodologyCode;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Méthodologie déclarée par un test (engagement-6, 11.13), table
 * `test_methodologies`.
 *
 * Le code désigne l'entrée du catalogue (MethodologyCode) ; nom, version et
 * publication sont recopiés à la sélection puis modifiables, pour que le test
 * garde la version réellement suivie. L'état de maintenance n'est pas stocké :
 * il se lit dans le catalogue, à jour de la version de l'application.
 *
 * `phase_mapping` associe à l'identifiant d'une phase du test le libellé de la
 * phase équivalente de la méthodologie (« Intelligence Gathering »…). C'est un
 * dictionnaire : MySQL peut réordonner ses clés, sans conséquence.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property MethodologyCode $code
 * @property string $name
 * @property string|null $version
 * @property string|null $published
 * @property array<string, string>|null $phase_mapping
 */
#[Fillable(['name', 'version', 'published', 'phase_mapping'])]
class TestMethodology extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Déclare une méthodologie dans un test. Une entrée du catalogue reprend son
	 * nom, sa version et sa date, sauf valeur fournie, et la correspondance des
	 * phases de 11.13, traduite en identifiants des phases du test.
	 *
	 * @param PenetrationTest $test Test qui déclare la méthodologie (phases chargées au besoin).
	 * @param MethodologyCode $code Entrée du catalogue.
	 * @param array<string, mixed> $data Nom (pour « Autre »), version et publication validés.
	 * @return self
	 */
	public static function declare(PenetrationTest $test, MethodologyCode $code, array $data): self
	{
		$methodology = new self([
			'name' => $code === MethodologyCode::Other ? $data['name'] : $code->label(),
			'version' => array_key_exists('version', $data) ? $data['version'] : $code->version(),
			'published' => array_key_exists('published', $data) ? $data['published'] : $code->published(),
		]);
		$methodology->tenant_id = $test->tenant_id;
		$methodology->test_id = $test->id;
		$methodology->code = $code;

		$mapping = [];
		$defaults = $code->defaultPhaseMapping();
		foreach ($test->phases as $phase) {
			if (isset($defaults[$phase->code->value])) {
				$mapping[$phase->id] = $defaults[$phase->code->value];
			}
		}
		$methodology->phase_mapping = $mapping === [] ? null : $mapping;
		$methodology->save();

		return $methodology;
	}

	/**
	 * Test qui déclare la méthodologie.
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
			'code' => MethodologyCode::class,
			'phase_mapping' => 'array',
		];
	}
}
