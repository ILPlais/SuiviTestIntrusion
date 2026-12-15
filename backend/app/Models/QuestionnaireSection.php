<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rubrique du questionnaire d'engagement d'une organisation (engagement-3,
 * 11.05) : titre, ordre, masquage et condition d'affichage.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $title
 * @property string|null $module Sous-module du périmètre documenté.
 * @property int $position
 * @property bool $hidden
 * @property array<string, mixed>|null $condition
 */
#[Fillable(['title', 'module', 'position', 'hidden', 'condition'])]
class QuestionnaireSection extends Model
{
	use BelongsToTenant;

	/**
	 * Questions de la rubrique, dans l'ordre.
	 *
	 * @return HasMany<QuestionnaireQuestion, $this>
	 */
	public function questions(): HasMany
	{
		return $this->hasMany(QuestionnaireQuestion::class, 'section_id')->orderBy('position')->orderBy('id');
	}

	/**
	 * Conversions des attributs.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'hidden' => 'boolean',
			'condition' => 'array',
			'position' => 'integer',
		];
	}
}
