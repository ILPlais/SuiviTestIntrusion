<?php

namespace App\Models;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
 * @property string|null $root_id Première version du document, ou null pour elle-même (ged-chiffree-8).
 * @property int $version Numéro de version, à partir de 1.
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $superseded_at Remplacée par une version plus récente.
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
	 * Purge quotidienne des preuves arrivées à échéance de rétention
	 * (ged-chiffree-8, 11.11) : pour chaque test dont la fin (prévue, à défaut
	 * le passage en Terminé) plus la durée de son organisation est passée,
	 * chaque document est purgé dans toutes ses versions, et audité.
	 *
	 * @return int Nombre de documents purgés.
	 */
	public static function purgeExpired(): int
	{
		return static::withoutTenantRestriction(function (): int {
			$purged = 0;
			$tests = PenetrationTest::query()
				->where(fn ($query) => $query->whereNotNull('planned_end')->orWhereNotNull('done_at'))
				->whereIn('id', static::query()->select('test_id'))
				->get();
			foreach ($tests as $test) {
				$until = $test->retentionUntil();
				if ($until === null || $until->isFuture()) {
					continue;
				}
				// Une ligne par document : la première version porte tout le groupe.
				static::query()->where('test_id', $test->id)->whereNull('root_id')->whereNull('replaces_id')
					->each(function (Document $document) use (&$purged, $until): void {
						$before = ['name' => $document->name, 'cipher_hash' => $document->cipher_hash, 'owner_id' => $document->owner_id, 'reason' => 'retention', 'retention_until' => $until->toIso8601ZuluString()];
						$versions = $document->purge();
						app(AuditLog::class)->record(AuditAction::DocumentPurged, $document, before: $before + ['versions' => $versions]);
						$purged++;
					});
			}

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
	 * Ouvre la session de téléversement qui remplacera le blob du document.
	 * Une session de remplacement abandonnée est purgée comme un dépôt
	 * inachevé ; le rechiffrement reste alors à faire (ged-chiffree-9).
	 *
	 * @param Document $document Document à rechiffrer.
	 * @param User $actor Détenteur de la CEK qui rechiffre.
	 * @return Document
	 */
	public static function openReplacement(Document $document, User $actor): Document
	{
		// Une seule session de remplacement à la fois par document.
		static::query()->where('replaces_id', $document->id)->get()->each(function (Document $pending): void {
			$pending->deleteBlob();
			$pending->delete();
		});

		$replacement = new self();
		$replacement->id = (string) Str::ulid();
		$replacement->tenant_id = $document->tenant_id;
		$replacement->test_id = $document->test_id;
		$replacement->owner_id = $document->owner_id;
		$replacement->created_by = $actor->id;
		$replacement->name = $document->name;
		$replacement->mime = $document->mime;
		$replacement->plain_size = $document->plain_size;
		$replacement->schema_crypto = $document->schema_crypto;
		$replacement->status = DocumentStatus::Uploading;
		$replacement->replaces_id = $document->id;
		$replacement->storage_path = sprintf(
			'%s/%s/%s/%s.bin',
			strtolower($document->tenant_id),
			strtolower($document->test_id),
			now()->format('Y/m'),
			strtolower($replacement->id),
		);
		$replacement->save();

		return $replacement;
	}

	/**
	 * Détenteurs du document dotés d'une clé publique : destinataires d'un
	 * rechiffrement, au format renvoyé au navigateur.
	 *
	 * @return list<array{user_id: int, public_key: string|null, key_fingerprint: string|null}>
	 */
	public function holderRecipients(): array
	{
		return User::query()
			->whereIn('id', $this->keyring()->pluck('user_id'))
			->whereNotNull('public_key')
			->orderBy('id')
			->get()
			->map(fn (User $user) => [
				'user_id' => $user->id,
				'public_key' => $user->public_key,
				'key_fingerprint' => $user->key_fingerprint,
			])->values()->all();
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
	 * Identifiant du document dans toutes ses versions : celui de la première.
	 *
	 * @return string
	 */
	public function groupId(): string
	{
		return $this->root_id ?? $this->id;
	}

	/**
	 * Versions du document (toutes, prêtes ou non), de la plus récente à la
	 * plus ancienne.
	 *
	 * @return Builder<Document>
	 */
	public function versionsQuery(): Builder
	{
		$group = $this->groupId();

		return self::query()
			->where(fn ($query) => $query->where('id', $group)->orWhere('root_id', $group))
			->orderByDesc('version');
	}

	/**
	 * Commentaires (sur la première version).
	 *
	 * @return HasMany<DocumentComment, $this>
	 */
	public function comments(): HasMany
	{
		return $this->hasMany(DocumentComment::class);
	}

	/**
	 * Mots-clés (sur la première version).
	 *
	 * @return HasMany<DocumentKeyword, $this>
	 */
	public function keywords(): HasMany
	{
		return $this->hasMany(DocumentKeyword::class);
	}

	/**
	 * Purge le document dans toutes ses versions : sessions de dépôt et de
	 * remplacement, blobs, trousseaux, liens, ACL, commentaires et mots-clés
	 * (11.11, « Rétention et purge »). Les lignes sont supprimées d'abord : un
	 * échec d'effacement laisse un blob orphelin, jamais un document sans blob.
	 *
	 * @return int Nombre de versions prêtes purgées.
	 */
	public function purge(): int
	{
		$group = $this->groupId();
		$versions = $this->versionsQuery()->get();
		$sessions = static::query()->whereIn('replaces_id', $versions->pluck('id'))->get();
		DB::transaction(function () use ($versions, $sessions, $group): void {
			$sessions->each(fn (Document $session) => $session->delete());
			// La première version en dernier : les suivantes la référencent.
			$versions->sortBy(fn (Document $version) => $version->id === $group ? 1 : 0)
				->each(fn (Document $version) => $version->delete());
		});
		$sessions->each(fn (Document $session) => $session->deleteBlob());
		$versions->each(fn (Document $version) => $version->deleteBlob());

		// Versions prêtes : une session de dépôt inachevée part avec elles sans compter.
		return $versions->where('status', DocumentStatus::Ready)->count();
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
			'version' => 'integer',
			'superseded_at' => 'datetime',
			'received_size' => 'integer',
			'parts_received' => 'integer',
		];
	}
}
