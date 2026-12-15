<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Document de la GED chiffrée (ged-chiffree-3, 11.11, 13.01) : métadonnées en
 * clair, blob chiffré sur le disque « ged », trousseau d'entrées PKESK.
 *
 * Le serveur ne manipule le blob qu'en octets opaques. Un document reste
 * « uploading » tant que sa session de téléversement n'est pas finalisée ; une
 * session abandonnée est purgée (blob compris) après suivi.ged.pending_hours
 * par la tâche planifiée suivi:purge-uploads.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int|null $owner_id
 * @property int|null $created_by
 * @property string $name
 * @property string $mime
 * @property int $plain_size
 * @property int|null $cipher_size
 * @property string|null $cipher_hash
 * @property string $schema_crypto
 * @property string $storage_path
 * @property DocumentStatus $status
 * @property int $received_size
 * @property int $parts_received
 * @property string|null $replaces_id Document remplacé par cette session (révocation forte).
 * @property bool $potentially_malicious Exécutable ou charge accepté par l'organisation (13.08).
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon $created_at
 */
#[Fillable(['name', 'mime', 'plain_size', 'schema_crypto'])]
class Document extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/** Seul format accepté en V1 (13.01). */
	public const SCHEMA_CRYPTO = 'openpgp-v6/seipd2-aes256-gcm';

	/**
	 * Taille maximale du blob pour un clair donné : surcoût de SEIPD v2 (16 octets
	 * de tag par bloc de 256 Kio, en-têtes et longueurs partielles) ; une marge de
	 * 32 octets par bloc et 4 Kio couvre les mesures de 13.01.
	 *
	 * @param int $plainSize Taille du clair.
	 * @return int
	 */
	public static function maxCipherSize(int $plainSize): int
	{
		return $plainSize + 32 * intdiv($plainSize + 262143, 262144) + 4096;
	}

	/**
	 * Disque des blobs.
	 *
	 * @return \Illuminate\Contracts\Filesystem\Filesystem
	 */
	public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
	{
		return Storage::disk('ged');
	}

	/**
	 * Disque local où s'assemblent les parties d'un dépôt en cours, avant la
	 * vérification et l'écriture du blob sur le disque « ged » (ged-chiffree-10).
	 *
	 * @return \Illuminate\Contracts\Filesystem\Filesystem
	 */
	public static function stagingDisk(): \Illuminate\Contracts\Filesystem\Filesystem
	{
		return Storage::disk('ged_staging');
	}

	/**
	 * Purge les sessions de téléversement abandonnées depuis plus de
	 * suivi.ged.pending_hours, blob partiel compris ; toutes organisations.
	 *
	 * @return int Nombre de sessions purgées.
	 */
	public static function purgeAbandonedUploads(): int
	{
		return static::withoutTenantRestriction(function (): int {
			$purged = 0;
			static::query()
				->where('status', DocumentStatus::Uploading)
				->where('created_at', '<', now()->subHours((int) config('suivi.ged.pending_hours')))
				->each(function (Document $document) use (&$purged): void {
					$document->deleteBlob();
					$document->delete();
					$purged++;
				});

			return $purged;
		});
	}

	/**
	 * Efface le blob du disque, s'il existe, ainsi que le blob partiel d'un
	 * dépôt en cours.
	 *
	 * @return void
	 */
	public function deleteBlob(): void
	{
		self::stagingDisk()->delete($this->storage_path);
		self::disk()->delete($this->storage_path);
	}

	/**
	 * Test du document.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Propriétaire (11.11).
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function owner(): BelongsTo
	{
		return $this->belongsTo(User::class, 'owner_id');
	}

	/**
	 * Objets métier auxquels le document est rattaché.
	 *
	 * @return HasMany<DocumentLink, $this>
	 */
	public function links(): HasMany
	{
		return $this->hasMany(DocumentLink::class);
	}

	/**
	 * Trousseau : une entrée par détenteur de la CEK.
	 *
	 * @return HasMany<KeyringEntry, $this>
	 */
	public function keyring(): HasMany
	{
		return $this->hasMany(KeyringEntry::class);
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'status' => DocumentStatus::class,
			'plain_size' => 'integer',
			'cipher_size' => 'integer',
			'potentially_malicious' => 'boolean',
			'received_size' => 'integer',
			'parts_received' => 'integer',
		];
	}
}
