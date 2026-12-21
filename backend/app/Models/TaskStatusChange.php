<?php

namespace App\Models;

use App\Enums\TaskStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Entrée de l'historique des statuts d'une tâche (deroulement-1, 11.08) : qui
 * l'a fait passer de quel statut à quel autre, quand, avec quel motif ou
 * commentaire de réouverture.
 *
 * Écrite uniquement par Task ; jamais modifiée ensuite.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $task_id
 * @property TaskStatus|null $from_status Nul pour la création de la tâche.
 * @property TaskStatus $to_status
 * @property int|null $user_id
 * @property string|null $comment
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon $created_at
 */
#[Fillable(['from_status', 'to_status', 'comment'])]
class TaskStatusChange extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Auteur du changement ; null si son compte a été purgé.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'user_id');
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'from_status' => TaskStatus::class,
			'to_status' => TaskStatus::class,
		];
	}
}
