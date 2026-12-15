<?php

namespace App\Models;

use App\Enums\ReencryptionReason;
use App\Enums\ShareRequestStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Demande de rechiffrement groupée par test (ged-chiffree-9, 13.05) : les
 * documents d'un test que le navigateur d'un détenteur doit rechiffrer après
 * le départ d'un détenteur ou une révocation forte. Elle s'adresse d'abord au
 * propriétaire de chaque document, puis, après une relance, aux autres
 * détenteurs ; le chef de projet et l'administrateur suivent l'avancement.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int|null $departed_user_id
 * @property ReencryptionReason $reason
 * @property ShareRequestStatus $status En attente, puis faite (mêmes états qu'un partage).
 * @property int|null $requested_by
 * @property int $reminders
 * @property \Illuminate\Support\Carbon|null $reminded_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class ReencryptionRequest extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Documents de la demande.
	 *
	 * @return HasMany<ReencryptionItem, $this>
	 */
	public function items(): HasMany
	{
		return $this->hasMany(ReencryptionItem::class, 'request_id');
	}

	/**
	 * Compte parti (pseudonymisé après une suppression).
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function departedUser(): BelongsTo
	{
		return $this->belongsTo(User::class, 'departed_user_id');
	}

	/**
	 * Test concerné.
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
			'reason' => ReencryptionReason::class,
			'status' => ShareRequestStatus::class,
			'reminders' => 'integer',
			'reminded_at' => 'datetime',
			'completed_at' => 'datetime',
		];
	}
}
