<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Commentaire d'un document de la GED (ged-chiffree-8, 11.11), en clair comme
 * le nom et le type (décision du 2026-12-15) : il ne doit contenir aucun
 * secret. Rattaché à la première version, il vaut pour toutes.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property int|null $user_id
 * @property string $body
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon $created_at
 */
#[Fillable(['body'])]
class DocumentComment extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Auteur du commentaire.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'user_id');
	}

	/**
	 * Document commenté (première version).
	 *
	 * @return BelongsTo<Document, $this>
	 */
	public function document(): BelongsTo
	{
		return $this->belongsTo(Document::class);
	}
}
