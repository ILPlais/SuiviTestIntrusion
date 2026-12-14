<?php

namespace App\Models;

use App\Enums\TenantRole;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membre de l'équipe d'un test (engagement-9, 13.05) : chef de projet ou testeur
 * affecté. L'équipe forme les détenteurs initiaux des CEK des contenus chiffrés
 * du test (ged-chiffree-3) ; le client final n'en fait jamais partie.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int $user_id
 * @property TenantRole $role
 * @property int|null $added_by
 */
#[Fillable(['user_id', 'role'])]
class TestMember extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Compte du membre.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function user(): BelongsTo
	{
		return $this->belongsTo(User::class);
	}

	/**
	 * Test de l'équipe.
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
		return ['role' => TenantRole::class];
	}
}
