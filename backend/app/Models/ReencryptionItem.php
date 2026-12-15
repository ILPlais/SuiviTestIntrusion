<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Document d'une demande de rechiffrement (ged-chiffree-9) : fait quand une
 * session de remplacement du document a été finalisée après la demande.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $request_id
 * @property string $document_id
 * @property int|null $completed_by
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class ReencryptionItem extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Demande groupée.
	 *
	 * @return BelongsTo<ReencryptionRequest, $this>
	 */
	public function request(): BelongsTo
	{
		return $this->belongsTo(ReencryptionRequest::class, 'request_id');
	}

	/**
	 * Document à rechiffrer.
	 *
	 * @return BelongsTo<Document, $this>
	 */
	public function document(): BelongsTo
	{
		return $this->belongsTo(Document::class, 'document_id');
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'completed_at' => 'datetime',
		];
	}
}
