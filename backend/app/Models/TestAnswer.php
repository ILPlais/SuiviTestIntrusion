<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Réponse d'un test à une question du questionnaire d'engagement
 * (engagement-3) : garde le libellé de la question et de sa rubrique au
 * moment de la réponse.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int|null $question_id
 * @property string $section_title
 * @property string $question_label
 * @property mixed $value
 * @property int|null $answered_by
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon $updated_at
 */
#[Fillable(['question_id', 'section_title', 'question_label', 'value'])]
class TestAnswer extends Model
{
	use BelongsToTenant;

	/**
	 * Auteur de la dernière réponse.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'answered_by');
	}

	/**
	 * Conversions des attributs.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'value' => 'json',
		];
	}
}
