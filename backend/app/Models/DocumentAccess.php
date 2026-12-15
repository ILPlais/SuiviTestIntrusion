<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ACL d'un document (ged-chiffree-5, 11.11) : ouvre le document à un compte de
 * l'organisation hors de l'équipe du test. Elle ne donne pas la clé : il faut
 * encore une entrée de trousseau (ET logique).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property int $user_id
 * @property int|null $granted_by
 */
#[Fillable(['user_id'])]
class DocumentAccess extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Table au singulier : une ligne par couple (document, compte).
	 *
	 * @var string
	 */
	protected $table = 'document_access';

	/**
	 * Bénéficiaire de l'accès.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function user(): BelongsTo
	{
		return $this->belongsTo(User::class);
	}
}
