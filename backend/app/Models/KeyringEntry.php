<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Entrée de trousseau (ged-chiffree-3, 13.01, 13.05) : la CEK d'un document,
 * chiffrée pour un utilisateur (PKESK v6 détaché, en Base64). Seul son
 * titulaire la reçoit ; le serveur ne sait pas l'ouvrir.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property int $user_id
 * @property string $pkesk
 * @property int|null $created_by
 */
#[Fillable(['user_id', 'pkesk'])]
#[Hidden(['pkesk'])]
class KeyringEntry extends Model
{
	use BelongsToTenant;
	use HasUlids;
}
