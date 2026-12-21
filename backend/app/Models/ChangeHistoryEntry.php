<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne de l'historique des modifications métier (deroulement-5, 11.08),
 * table `change_history` : un champ d'une entité principale, son ancienne et
 * sa nouvelle valeur, l'auteur et la date. Écrite par le trait
 * App\History\RecordsChangeHistory, jamais modifiée ensuite.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property int|null $user_id
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $created_at
 */
#[Fillable(['subject_type', 'subject_id', 'field', 'old_value', 'new_value'])]
class ChangeHistoryEntry extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/** Types d'entités tracés. */
	public const SUBJECT_TYPES = ['test', 'task', 'vulnerability', 'remediation', 'execution'];

	/** Colonnes de service jamais tracées. */
	public const SERVICE_FIELDS = ['id', 'tenant_id', 'test_id', 'created_at', 'updated_at', 'created_by', 'updated_by', 'version'];

	/** Longueur maximale d'une valeur conservée, en caractères. */
	public const MAX_LENGTH = 10000;

	/** Pas de date de modification : une ligne de l'historique ne change pas. */
	public const UPDATED_AT = null;

	/**
	 * Table au singulier : « historique » est un nom collectif.
	 *
	 * @var string
	 */
	protected $table = 'change_history';

	/**
	 * Auteur de la modification.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'user_id');
	}
}
