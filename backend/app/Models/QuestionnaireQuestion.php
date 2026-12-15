<?php

namespace App\Models;

use App\Enums\QuestionType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Question du questionnaire d'engagement d'une organisation (engagement-3,
 * 11.05).
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $section_id
 * @property string $label
 * @property string|null $help
 * @property QuestionType $answer_type
 * @property list<array{value: string, label: string, suggests?: string}>|null $options
 * @property bool $client_editable Rubrique ouverte au client.
 * @property array<string, mixed>|null $condition
 * @property string|null $suggests Sous-module suggéré par une réponse positive.
 * @property int $position
 * @property bool $hidden
 */
#[Fillable(['label', 'help', 'answer_type', 'options', 'client_editable', 'condition', 'suggests', 'position', 'hidden'])]
class QuestionnaireQuestion extends Model
{
	use BelongsToTenant;

	/**
	 * Rubrique de la question.
	 *
	 * @return BelongsTo<QuestionnaireSection, $this>
	 */
	public function section(): BelongsTo
	{
		return $this->belongsTo(QuestionnaireSection::class, 'section_id');
	}

	/**
	 * Conversions des attributs.
	 *
	 * @return array<string, string|class-string>
	 */
	protected function casts(): array
	{
		return [
			'answer_type' => QuestionType::class,
			'options' => 'array',
			'condition' => 'array',
			'client_editable' => 'boolean',
			'hidden' => 'boolean',
			'position' => 'integer',
		];
	}
}
