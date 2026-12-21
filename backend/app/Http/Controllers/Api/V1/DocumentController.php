<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ScopeObjectType;
use App\Ged\KeyringDeparture;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentAccess;
use App\Models\DocumentComment;
use App\Models\DocumentKeyword;
use App\Models\DocumentLink;
use App\Models\KeyringEntry;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\ScopeObject;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\ToolExecution;
use App\Models\User;
use App\Models\Vulnerability;
use App\Policies\DocumentPolicy;
use App\Policies\PenetrationTestPolicy;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dépôt de preuves chiffrées dans la GED (ged-chiffree-3, 11.11, 13.01, 13.05).
 *
 * Le navigateur chiffre la preuve (CEK aléatoire, blob SEIPD v2) et envoie le
 * blob par parties de 16 Mio, choix du 2026-12-14 fondé sur la preuve de
 * faisabilité de 13.01 (mémoire bornée jusqu'à 1 Gio) :
 *
 * 1. ouverture : métadonnées (nom, type, taille du clair) et liens ;
 * 2. parties numérotées, reçues dans l'ordre et ajoutées au blob, dont la
 *    taille reste bornée par le surcoût maximal du chiffrement ;
 * 3. finalisation : taille, SHA-256 et trousseau d'équipe, connus du
 *    navigateur à la fin du chiffrement ; le serveur vérifie la taille et le
 *    hash du blob reçu avant de rendre le document visible.
 *
 * Le trousseau doit couvrir exactement l'équipe du test (membres dotés d'une
 * clé) : le client final n'en fait jamais partie (13.05). Le serveur ne lit
 * jamais le clair ; il assemble des octets opaques sur un disque local, puis,
 * vérifiés, les écrit en flux sur le disque « ged », local ou S3 (ged-chiffree-10).
 * L'ouverture et la finalisation relèvent de la classe Écriture lourde ; les
 * parties, rattachées à une session ouverte, ne passent qu'une à la fois.
 *
 * Versions (ged-chiffree-8) : une session ouverte par storeVersion() finalise
 * une nouvelle version, chiffrée pour les détenteurs de la version
 * courante ; celle-ci est marquée remplacée et reste lisible dans l'historique.
 * La liste ne montre que la dernière version et se filtre sur les métadonnées
 * en clair (nom, type, mots-clés, commentaires), jamais sur le contenu.
 */
class DocumentController extends Controller
{
	/** Raisons d'un refus de fichier (13.08). */
	private const REJECTION_REASONS = ['too_large', 'type_not_allowed', 'extension_mismatch', 'executable'];

	/**
	 * Documents visibles d'un test (dernière version), avec leurs liens et
	 * l'indication d'une clé pour l'utilisateur courant ; `search` filtre sur les
	 * métadonnées en clair seulement (ged-chiffree-8).
	 *
	 * @param Request $request Requête courante, avec `search` facultatif.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('viewAny', [Document::class, $test]);
		$user = $this->user($request);
		$request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100']]);
		$search = trim((string) $request->query('search', ''));

		$documents = Document::query()
			->where('test_id', $test->id)
			->where('status', DocumentStatus::Ready)
			->whereNull('superseded_at')
			->when($search !== '', fn ($query) => $this->searchMetadata($query, $search))
			// Hors de l'équipe et de la direction du test : documents ouverts par une ACL seulement.
			->when(! DocumentPolicy::seesWholeTest($user, $test), fn ($query) => $query->whereIn(
				'id',
				DocumentAccess::query()->where('user_id', $user->id)->select('document_id'),
			))
			->with(['links', 'owner'])
			->withExists(['keyring as has_key' => fn ($query) => $query->where('user_id', $user->id)])
			->orderByDesc('created_at')
			->orderByDesc('id')
			->get();
		self::loadGroupMetadata($documents);

		return new JsonResponse([
			'data' => $documents->map(fn (Document $document) => $this->present($document, $user))->all(),
			'meta' => [
				'upload_policy' => $this->uploadPolicy($test),
				// Échéance de rétention des preuves du test, ou null tant que sa fin n'est pas connue.
				'retention_until' => $test->retentionUntil()?->toIso8601ZuluString(),
			],
		]);
	}

	/**
	 * Audite un fichier refusé par les contrôles du navigateur, avant tout envoi
	 * (ged-chiffree-7, 13.08) : métadonnées et raison, jamais de contenu.
	 *
	 * @param Request $request Requête portant le nom, la taille, le type détecté et la raison.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function reject(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [Document::class, $test]);
		$valid = $request->validate([
			'name' => ['required', 'string', 'max:255'],
			'size' => ['required', 'integer', 'min:0'],
			'mime' => ['nullable', 'string', 'max:255'],
			'reason' => ['required', Rule::in(self::REJECTION_REASONS)],
		]);
		$this->auditRejection($test, $this->user($request), $valid['name'], (int) $valid['size'], $valid['mime'] ?? null, $valid['reason'], 'browser');

		return new JsonResponse(null, 204);
	}

	/**
	 * Fiche d'un document, avec l'entrée de trousseau de l'utilisateur courant
	 * (PKESK en Base64), ou null s'il n'en détient pas (ged-chiffree-4).
	 *
	 * @param Request $request Requête courante.
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('view', $document);
		$user = $this->user($request);
		/** @var KeyringEntry|null $entry */
		$entry = $document->keyring()->where('user_id', $user->id)->first();

		return new JsonResponse(['data' => $this->present($document->load('links', 'owner'), $user) + [
			'pkesk' => $entry?->pkesk,
		]]);
	}

	/**
	 * Blob chiffré, en octets opaques (13.04 : application/octet-stream en
	 * pièce jointe, sans le nom d'origine). Le navigateur vérifie son hash avant
	 * d'en livrer le clair.
	 *
	 * Le blob est lu en flux sur le disque « ged », local ou S3 (ged-chiffree-10) :
	 * le serveur ne le charge jamais en mémoire.
	 *
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return StreamedResponse
	 */
	public function blob(Document $document): StreamedResponse
	{
		Gate::authorize('view', $document);
		abort_if($document->status !== DocumentStatus::Ready, 404);

		return new StreamedResponse(function () use ($document): void {
			$source = Document::disk()->readStream($document->storage_path);
			if (! is_resource($source)) {
				return;
			}
			$target = fopen('php://output', 'wb');
			try {
				if ($target !== false) {
					stream_copy_to_stream($source, $target);
				}
			} finally {
				fclose($source);
				if ($target !== false) {
					fclose($target);
				}
			}
		}, 200, [
			'Content-Type' => 'application/octet-stream',
			'Content-Length' => (string) $document->cipher_size,
			// Nom neutre (13.04) : identifiant seul, jamais le nom d'origine.
			'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, strtolower($document->id).'.bin'),
			'Cache-Control' => 'private, no-store',
		]);
	}

	/**
	 * Ouvre une session de téléversement : métadonnées et liens.
	 *
	 * @param Request $request Requête portant les métadonnées et les liens.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('create', [Document::class, $test]);

		$valid = $request->validate([
			'name' => ['required', 'string', 'max:255'],
			'mime' => ['required', 'string', 'max:255'],
			'plain_size' => ['required', 'integer', 'min:0'],
			'executable' => ['sometimes', 'boolean'],
			'confirm_malicious' => ['sometimes', 'boolean'],
			'schema_crypto' => ['required', Rule::in([Document::SCHEMA_CRYPTO])],
			'links' => ['required', 'array', 'min:1', 'max:20'],
			'links.*.type' => ['required', Rule::in(array_keys(DocumentLink::TYPES))],
			'links.*.id' => ['required', 'string', 'size:26'],
		]);
		$user = $this->user($request);
		$executable = (bool) ($valid['executable'] ?? false);
		$this->checkFile($test, $user, $valid['name'], (int) $valid['plain_size'], $valid['mime'], $executable, (bool) ($valid['confirm_malicious'] ?? false));
		$this->checkLinks($test, $valid['links']);
		$this->checkExecutionContent($valid['links'], $user);

		$document = DB::transaction(function () use ($valid, $test, $user, $executable): Document {
			$document = new Document($valid);
			$document->potentially_malicious = $executable;
			$document->id = (string) Str::ulid();
			$document->tenant_id = $test->tenant_id;
			$document->test_id = $test->id;
			$document->owner_id = $user->id;
			$document->created_by = $user->id;
			$document->status = DocumentStatus::Uploading;
			// Aucun nom d'origine dans le chemin (11.11) : identifiant seul.
			$document->storage_path = sprintf('%s/%s/%s/%s.bin', strtolower($test->tenant_id), strtolower($test->id), now()->format('Y/m'), strtolower($document->id));
			$document->save();

			foreach ($valid['links'] as $link) {
				$entry = new DocumentLink(['linkable_type' => $link['type'], 'linkable_id' => $link['id']]);
				$entry->tenant_id = $test->tenant_id;
				$document->links()->save($entry);
			}

			return $document;
		});

		return new JsonResponse(['data' => $this->present($document->load('links', 'owner'), $user) + [
			'part_size' => (int) config('suivi.ged.part_size'),
		]], 201);
	}

	/**
	 * Historique des versions d'un document, de la plus récente à la plus
	 * ancienne ; chacune se lit avec sa propre entrée de trousseau.
	 *
	 * @param Request $request Requête courante.
	 * @param Document $document Une version du document (404 sinon).
	 * @return JsonResponse
	 */
	public function versions(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('view', $document);
		$user = $this->user($request);
		$versions = $document->versionsQuery()
			->where('status', DocumentStatus::Ready)
			->with(['links', 'owner'])
			->withExists(['keyring as has_key' => fn ($query) => $query->where('user_id', $user->id)])
			->get()
			// Une ACL ne vaut que pour les versions qu'elle couvre.
			->filter(fn (Document $version) => Gate::allows('view', $version))
			->values();
		self::loadGroupMetadata($versions);

		return new JsonResponse(['data' => $versions->map(fn (Document $version) => $this->present($version, $user))->all()]);
	}

	/**
	 * Ouvre le dépôt d'une nouvelle version : mêmes contrôles qu'un dépôt ;
	 * renvoie les clés publiques des détenteurs de la version courante, pour
	 * qui le navigateur chiffre la nouvelle CEK.
	 *
	 * @param Request $request Requête portant les métadonnées du fichier.
	 * @param Document $document Version courante du document (404 sinon).
	 * @return JsonResponse
	 */
	public function storeVersion(Request $request, Document $document): JsonResponse
	{
		/** @var PenetrationTest $test */
		$test = $document->test;
		Gate::authorize('create', [Document::class, $test]);
		abort_if($document->status !== DocumentStatus::Ready || $document->superseded_at !== null, 409);
		// Contenu d'une exécution (deroulement-6) : remplacé par son auteur ou le
		// chef de projet, jamais pour une exécution importée (11.08).
		$executionId = $document->links()->where('linkable_type', 'tool_execution')->value('linkable_id');
		if ($executionId !== null) {
			/** @var ToolExecution $execution */
			$execution = ToolExecution::query()->findOrFail($executionId);
			abort_if($execution->origin === 'import' || ! self::editsExecution($execution, $this->user($request)), 403);
		}
		$valid = $request->validate([
			'name' => ['required', 'string', 'max:255'],
			'mime' => ['required', 'string', 'max:255'],
			'plain_size' => ['required', 'integer', 'min:0'],
			'executable' => ['sometimes', 'boolean'],
			'confirm_malicious' => ['sometimes', 'boolean'],
			'schema_crypto' => ['required', Rule::in([Document::SCHEMA_CRYPTO])],
		]);
		$user = $this->user($request);
		$executable = (bool) ($valid['executable'] ?? false);
		$this->checkFile($test, $user, $valid['name'], (int) $valid['plain_size'], $valid['mime'], $executable, (bool) ($valid['confirm_malicious'] ?? false));

		$version = new Document($valid);
		$version->potentially_malicious = $executable;
		$version->id = (string) Str::ulid();
		$version->tenant_id = $test->tenant_id;
		$version->test_id = $test->id;
		$version->owner_id = $document->owner_id;
		$version->created_by = $user->id;
		$version->status = DocumentStatus::Uploading;
		$version->root_id = $document->groupId();
		$version->version = (int) $document->versionsQuery()->max('version') + 1;
		$version->storage_path = sprintf('%s/%s/%s/%s.bin', strtolower($test->tenant_id), strtolower($test->id), now()->format('Y/m'), strtolower($version->id));
		$version->save();

		return new JsonResponse(['data' => [
			'id' => $version->id,
			'version' => $version->version,
			'part_size' => (int) config('suivi.ged.part_size'),
			'recipients' => $document->holderRecipients(),
		]], 201);
	}

	/**
	 * Reçoit une partie du blob, dans l'ordre, et l'ajoute à la fin du fichier.
	 *
	 * @param Request $request Requête multipart portant le champ `part`.
	 * @param Document $document Document en cours de dépôt.
	 * @param int $number Numéro de la partie, à partir de 0.
	 * @return JsonResponse
	 */
	public function part(Request $request, Document $document, int $number): JsonResponse
	{
		Gate::authorize('upload', $document);
		// Une partie dépasse la taille visée d'au plus un bloc chiffré ; marge de 1 Mio.
		$maxKilobytes = intdiv((int) config('suivi.ged.part_size'), 1024) + 1024;
		$request->validate(['part' => ['required', 'file', 'max:'.$maxKilobytes]]);
		/** @var UploadedFile $part */
		$part = $request->file('part');

		$state = DB::transaction(function () use ($document, $number, $part): Document {
			$locked = Document::query()->lockForUpdate()->findOrFail($document->id);
			abort_if($locked->status !== DocumentStatus::Uploading || $number !== $locked->parts_received, 409);
			$size = (int) $part->getSize();
			if ($locked->received_size + $size > Document::maxCipherSize($locked->plain_size)) {
				throw ValidationException::withMessages(['part' => [__('validation.custom.part.too_large')]]);
			}

			$this->append($locked->storage_path, $part, $number === 0);
			$locked->received_size += $size;
			$locked->parts_received++;
			$locked->save();

			return $locked;
		});

		return new JsonResponse(['data' => ['received_size' => $state->received_size, 'parts_received' => $state->parts_received]]);
	}

	/**
	 * Finalise le dépôt : la taille et le hash du blob reçu doivent être ceux
	 * annoncés (sinon, le dépôt est supprimé) et le trousseau couvrir l'équipe.
	 *
	 * @param Request $request Requête portant la taille, le hash et le trousseau.
	 * @param Document $document Document en cours de dépôt.
	 * @return JsonResponse
	 */
	public function complete(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('upload', $document);
		abort_if($document->status !== DocumentStatus::Uploading, 409);
		$valid = $request->validate([
			'cipher_size' => ['required', 'integer', 'min:1'],
			'cipher_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
			'keyring' => ['required', 'array', 'min:1', 'max:200'],
			'keyring.*.user_id' => ['required', 'integer', 'distinct'],
			'keyring.*.pkesk' => ['required', 'string', 'max:2048', 'regex:/^[A-Za-z0-9+\/]+={0,2}$/'],
		]);
		$this->checkCipherSize($document->plain_size, (int) $valid['cipher_size']);
		/** @var PenetrationTest $test */
		$test = $document->test;
		$original = $document->replaces_id === null ? null : Document::query()->find($document->replaces_id);
		// Nouvelle version : chiffrée pour les détenteurs de la version courante.
		$head = $document->root_id === null || $original instanceof Document ? null : $this->currentVersion($document);
		if ($original instanceof Document) {
			$this->checkHolders($original, $valid['keyring']);
		} elseif ($head instanceof Document) {
			$this->checkHolders($head, $valid['keyring']);
		} else {
			$this->checkKeyring($test, $valid['keyring']);
		}

		// Vérification sur le disque local d'assemblage, puis écriture en flux du
		// blob sur le disque « ged », local ou S3 (ged-chiffree-10).
		$staging = Document::stagingDisk();
		$intact = $document->received_size === (int) $valid['cipher_size']
			&& $staging->exists($document->storage_path)
			&& $staging->size($document->storage_path) === (int) $valid['cipher_size']
			&& hash_equals($valid['cipher_hash'], (string) hash_file('sha256', $staging->path($document->storage_path)));
		if (! $intact) {
			$document->deleteBlob();
			$document->delete();
			throw ValidationException::withMessages(['cipher_hash' => [__('validation.custom.cipher_hash.mismatch')]]);
		}
		$this->publish($document->storage_path);

		$user = $this->user($request);
		if ($original instanceof Document) {
			return $this->replace($original, $document, $valid, $user);
		}
		DB::transaction(function () use ($document, $valid, $user, $head): void {
			if ($head instanceof Document) {
				$this->supersede($head, $document);
			}
			foreach ($valid['keyring'] as $item) {
				$entry = new KeyringEntry(['user_id' => (int) $item['user_id'], 'pkesk' => $item['pkesk']]);
				$entry->tenant_id = $document->tenant_id;
				$entry->created_by = $user->id;
				$document->keyring()->save($entry);
			}
			$document->cipher_size = (int) $valid['cipher_size'];
			$document->cipher_hash = $valid['cipher_hash'];
			$document->status = DocumentStatus::Ready;
			$document->save();
		});
		$document->load('links', 'keyring', 'owner');
		app(AuditLog::class)->record(AuditAction::DocumentUploaded, $document, after: [
			'name' => $document->name,
			'mime' => $document->mime,
			'plain_size' => $document->plain_size,
			'cipher_size' => $document->cipher_size,
			'cipher_hash' => $document->cipher_hash,
			'potentially_malicious' => $document->potentially_malicious,
			'version' => $document->version,
			'root_id' => $document->root_id,
			'links' => $document->links->map(fn (DocumentLink $link) => $link->linkable_type.':'.$link->linkable_id)->all(),
			'keyring' => $document->keyring->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
		], actor: $user);

		return new JsonResponse(['data' => $this->present($document, $user)]);
	}

	/**
	 * Abandonne un dépôt inachevé : ligne et blob partiel supprimés.
	 *
	 * @param Document $document Document en cours de dépôt.
	 * @return JsonResponse
	 */
	public function abort(Document $document): JsonResponse
	{
		Gate::authorize('upload', $document);
		abort_if($document->status !== DocumentStatus::Uploading, 409);

		$document->deleteBlob();
		$document->delete();

		return new JsonResponse(null, 204);
	}

	/**
	 * Politique de dépôt communiquée au navigateur, qui contrôle le fichier
	 * avant chiffrement (13.08) : taille maximale, types réels acceptés et
	 * acceptation des exécutables par l'organisation du test.
	 *
	 * @param PenetrationTest $test Test visé.
	 * @return array{max_file_size: int, allowed_types: list<string>, allow_executables: bool}
	 */
	private function uploadPolicy(PenetrationTest $test): array
	{
		/** @var list<string> $types */
		$types = config('suivi.ged.allowed_types');

		return [
			'max_file_size' => (int) config('suivi.ged.max_file_size'),
			'allowed_types' => $types,
			'allow_executables' => $this->allowsExecutables($test),
		];
	}

	/**
	 * Vrai si l'organisation du test accepte les exécutables et les charges.
	 *
	 * @param PenetrationTest $test Test visé.
	 * @return bool
	 */
	private function allowsExecutables(PenetrationTest $test): bool
	{
		// Lecture hors filtre : le paramètre vaut pour tout membre de l'équipe.
		return (bool) Tenant::query()->withoutGlobalScope(TenantScope::class)->whereKey($test->tenant_id)->value('allow_executables');
	}

	/**
	 * Revérifie côté serveur la déclaration du navigateur (13.08) : taille du
	 * clair, type réel dans la liste, exécutable accepté par l'organisation et
	 * confirmé par l'auteur. Tout refus, sauf la confirmation manquante, est
	 * audité avant l'erreur de validation.
	 *
	 * @param PenetrationTest $test Test visé.
	 * @param User $user Auteur du dépôt.
	 * @param string $name Nom du fichier.
	 * @param int $size Taille du clair.
	 * @param string $mime Type réel déclaré.
	 * @param bool $executable Vrai si le navigateur a détecté un exécutable ou une charge.
	 * @param bool $confirmed Vrai si l'auteur a confirmé le dépôt d'un tel fichier.
	 * @return void
	 *
	 * @throws ValidationException
	 */
	private function checkFile(PenetrationTest $test, User $user, string $name, int $size, string $mime, bool $executable, bool $confirmed): void
	{
		/** @var list<string> $types */
		$types = config('suivi.ged.allowed_types');
		$maxSize = (int) config('suivi.ged.max_file_size');
		$failure = match (true) {
			$size > $maxSize => ['too_large', 'plain_size', __('validation.max.numeric', ['attribute' => 'plain_size', 'max' => $maxSize])],
			! in_array(strtolower($mime), $types, true) => ['type_not_allowed', 'mime', __('validation.custom.mime.not_allowed')],
			$executable && ! $this->allowsExecutables($test) => ['executable', 'executable', __('validation.custom.executable.refused')],
			default => null,
		};
		if ($failure !== null) {
			$this->auditRejection($test, $user, $name, $size, $mime, $failure[0], 'server');
			throw ValidationException::withMessages([$failure[1] => [$failure[2]]]);
		}
		if ($executable && ! $confirmed) {
			throw ValidationException::withMessages(['confirm_malicious' => [__('validation.custom.confirm_malicious.required')]]);
		}
	}

	/**
	 * Inscrit un refus de fichier au journal d'audit (13.08).
	 *
	 * @param PenetrationTest $test Test visé.
	 * @param User $user Auteur du dépôt refusé.
	 * @param string $name Nom du fichier.
	 * @param int $size Taille du clair.
	 * @param string|null $mime Type réel détecté.
	 * @param string $reason Raison (REJECTION_REASONS).
	 * @param string $by Contrôle à l'origine du refus : `browser` ou `server`.
	 * @return void
	 */
	private function auditRejection(PenetrationTest $test, User $user, string $name, int $size, ?string $mime, string $reason, string $by): void
	{
		app(AuditLog::class)->record(AuditAction::DocumentRejected, $test, after: [
			'name' => $name,
			'size' => $size,
			'mime' => $mime,
			'reason' => $reason,
			'checked_by' => $by,
		], actor: $user);
	}

	/**
	 * Borne la taille annoncée du blob par celle du clair et le surcoût maximal
	 * du chiffrement (Document::maxCipherSize).
	 *
	 * @param int $plainSize Taille du clair.
	 * @param int $cipherSize Taille annoncée du blob.
	 * @return void
	 */
	private function checkCipherSize(int $plainSize, int $cipherSize): void
	{
		if ($cipherSize <= $plainSize || $cipherSize > Document::maxCipherSize($plainSize)) {
			throw ValidationException::withMessages(['cipher_size' => [__('validation.custom.cipher_size.inconsistent')]]);
		}
	}

	/**
	 * Vérifie que chaque objet lié appartient au test.
	 *
	 * @param PenetrationTest $test Test du document.
	 * @param array<int, array{type: string, id: string}> $links Liens demandés.
	 * @return void
	 */
	private function checkLinks(PenetrationTest $test, array $links): void
	{
		foreach ($links as $link) {
			$belongs = match ($link['type']) {
				'test' => $link['id'] === $test->id,
				'phase' => Phase::query()->whereKey($link['id'])->where('test_id', $test->id)->exists(),
				'vulnerability' => Vulnerability::query()->whereKey($link['id'])->where('test_id', $test->id)->exists(),
				// Seuls les comptes de test portent un secret (engagement-7).
				'scope_object' => ScopeObject::query()->whereKey($link['id'])->where('test_id', $test->id)->where('type', ScopeObjectType::Account->value)->exists(),
				// Contenu d'une exécution d'outil (deroulement-6) : une seule par document.
				'tool_execution' => ToolExecution::query()->whereKey($link['id'])->where('test_id', $test->id)->exists(),
				default => false,
			};
			if (! $belongs) {
				throw ValidationException::withMessages(['links' => [__('validation.custom.links.foreign')]]);
			}
		}
	}

	/**
	 * Contenu d'une exécution d'outil (deroulement-6) : seul son auteur, ou le
	 * chef de projet, le dépose (403), comme il modifie l'exécution. Elle n'a
	 * qu'un document : il se remplace par une nouvelle version, jamais par un
	 * second document (409). Un dépôt en cours compte, pour qu'un double envoi
	 * ne crée pas deux contenus ; un dépôt abandonné depuis le délai de purge,
	 * non. Pour une exécution importée, ce premier dépôt est le fichier importé
	 * (deroulement-7), ensuite figé (storeVersion()).
	 *
	 * @param array<int, array{type: string, id: string}> $links Liens demandés.
	 * @param User $user Auteur du dépôt.
	 * @return void
	 */
	private function checkExecutionContent(array $links, User $user): void
	{
		foreach ($links as $link) {
			if ($link['type'] !== 'tool_execution') {
				continue;
			}
			/** @var ToolExecution $execution */
			$execution = ToolExecution::query()->findOrFail($link['id']);
			abort_unless(self::editsExecution($execution, $user), 403);
			$exists = Document::query()
				->where(fn ($query) => $query->where('status', DocumentStatus::Ready)->orWhere(fn ($pending) => $pending
					->where('status', DocumentStatus::Uploading)
					->where('created_at', '>', now()->subHours((int) config('suivi.ged.pending_hours')))))
				->whereHas('links', fn ($query) => $query->where('linkable_type', 'tool_execution')->where('linkable_id', $link['id']))
				->exists();
			abort_if($exists, 409);
		}
	}

	/**
	 * Vrai si l'utilisateur peut écrire le contenu de l'exécution : son
	 * auteur, ou le chef de projet (ou l'administrateur d'instance).
	 *
	 * @param ToolExecution $execution Exécution visée.
	 * @param User $user Utilisateur courant.
	 * @return bool
	 */
	private static function editsExecution(ToolExecution $execution, User $user): bool
	{
		return $execution->user_id === $user->id || PenetrationTestPolicy::manages($user, $user->roleIn($execution->tenant_id));
	}

	/**
	 * Le trousseau initial couvre exactement les membres de l'équipe dotés d'une
	 * clé (13.05) : ni oubli, ni compte étranger à l'équipe, client final compris.
	 *
	 * @param PenetrationTest $test Test du document.
	 * @param array<int, array{user_id: int|string, pkesk: string}> $keyring Entrées reçues.
	 * @return void
	 */
	private function checkKeyring(PenetrationTest $test, array $keyring): void
	{
		$expected = $test->members()->with('user')->get()
			->filter(fn (TestMember $member) => $member->user instanceof User && $member->user->public_key !== null)
			->map(fn (TestMember $member) => (int) $member->user_id)->sort()->values()->all();
		$received = collect($keyring)->map(fn (array $entry) => (int) $entry['user_id'])->sort()->values()->all();

		if ($expected !== $received) {
			throw ValidationException::withMessages(['keyring' => [__('validation.custom.keyring.team_mismatch')]]);
		}
	}

	/**
	 * Le trousseau d'un rechiffrement doit couvrir exactement les détenteurs
	 * restants du document remplacé (révocation forte, ged-chiffree-6).
	 *
	 * @param Document $original Document remplacé.
	 * @param array<int, array{user_id: int|string, pkesk: string}> $keyring Entrées reçues.
	 * @return void
	 */
	private function checkHolders(Document $original, array $keyring): void
	{
		$expected = $original->keyring()->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
		$received = collect($keyring)->map(fn (array $entry) => (int) $entry['user_id'])->sort()->values()->all();

		if ($expected !== $received) {
			throw ValidationException::withMessages(['keyring' => [__('validation.custom.keyring.holders_mismatch')]]);
		}
	}

	/**
	 * Version courante (prête, non remplacée) du document d'une session de
	 * nouvelle version.
	 *
	 * @param Document $session Session de dépôt d'une nouvelle version.
	 * @return Document
	 */
	private function currentVersion(Document $session): Document
	{
		/** @var Document|null $head */
		$head = $session->versionsQuery()
			->where('status', DocumentStatus::Ready)
			->whereNull('superseded_at')
			->first();
		abort_unless($head instanceof Document, 409);

		return $head;
	}

	/**
	 * Fait d'une session finalisée la version courante : la précédente est
	 * marquée remplacée (elle reste lisible) ; la nouvelle reprend ses liens,
	 * ses ACL et son propriétaire.
	 *
	 * @param Document $head Version courante.
	 * @param Document $version Nouvelle version.
	 * @return void
	 */
	private function supersede(Document $head, Document $version): void
	{
		$head->superseded_at = now();
		$head->save();
		// Numéro fixé à la finalisation : une session abandonnée ne laisse pas de trou.
		$version->version = $head->version + 1;
		$version->owner_id = $head->owner_id;
		foreach ($head->links()->get() as $link) {
			$copy = new DocumentLink(['linkable_type' => $link->linkable_type, 'linkable_id' => $link->linkable_id]);
			$copy->tenant_id = $version->tenant_id;
			$version->links()->save($copy);
		}
		foreach (DocumentAccess::query()->where('document_id', $head->id)->get() as $access) {
			$copy = $access->replicate();
			$copy->document_id = $version->id;
			$copy->save();
		}
	}

	/**
	 * Filtre sur les métadonnées en clair (ged-chiffree-8) : nom, type,
	 * mots-clés et commentaires du document, jamais son contenu chiffré.
	 *
	 * @param \Illuminate\Database\Eloquent\Builder<Document> $query Requête des documents.
	 * @param string $search Texte cherché.
	 * @return void
	 */
	private function searchMetadata(\Illuminate\Database\Eloquent\Builder $query, string $search): void
	{
		// Recherche littérale : les jokers de LIKE sont neutralisés.
		$like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
		$group = DB::raw('coalesce(root_id, id)');
		$query->where(fn ($inner) => $inner
			->whereRaw('lower(name) like ?', [$like])
			->orWhereRaw('lower(mime) like ?', [$like])
			->orWhereIn($group, DocumentKeyword::query()->whereRaw('keyword like ?', [$like])->select('document_id'))
			->orWhereIn($group, DocumentComment::query()->whereRaw('lower(body) like ?', [$like])->select('document_id')));
	}

	/**
	 * Charge les mots-clés et le nombre de commentaires de chaque document,
	 * portés par la première version, en deux requêtes.
	 *
	 * @param \Illuminate\Support\Collection<int, Document> $documents Documents à présenter.
	 * @return void
	 */
	public static function loadGroupMetadata(\Illuminate\Support\Collection $documents): void
	{
		$groups = $documents->map(fn (Document $document) => $document->groupId())->unique()->values();
		$keywords = DocumentKeyword::query()->whereIn('document_id', $groups)->orderBy('keyword')->get()->groupBy('document_id');
		$comments = DocumentComment::query()->whereIn('document_id', $groups)
			->selectRaw('document_id, count(*) as total')->groupBy('document_id')->pluck('total', 'document_id');
		foreach ($documents as $document) {
			$document->setAttribute('keyword_list', $keywords->get($document->groupId(), collect())->pluck('keyword')->all());
			$document->setAttribute('comments_count', (int) ($comments[$document->groupId()] ?? 0));
		}
	}

	/**
	 * Remplace le blob et le trousseau d'un document par ceux d'une session de
	 * rechiffrement vérifiée : l'identifiant, les liens et les ACL restent ;
	 * l'ancien blob est supprimé, la session disparaît (ged-chiffree-6) et les
	 * demandes de rechiffrement du document sont soldées (ged-chiffree-9).
	 *
	 * @param Document $original Document remplacé.
	 * @param Document $replacement Session de rechiffrement finalisée.
	 * @param array{cipher_size: int|string, cipher_hash: string, keyring: array<int, array{user_id: int|string, pkesk: string}>} $valid Finalisation validée.
	 * @param User $user Révocateur.
	 * @return JsonResponse
	 */
	private function replace(Document $original, Document $replacement, array $valid, User $user): JsonResponse
	{
		$oldPath = $original->storage_path;
		DB::transaction(function () use ($original, $replacement, $valid, $user): void {
			$original->keyring()->delete();
			foreach ($valid['keyring'] as $item) {
				$entry = new KeyringEntry(['user_id' => (int) $item['user_id'], 'pkesk' => $item['pkesk']]);
				$entry->tenant_id = $original->tenant_id;
				$entry->created_by = $user->id;
				$original->keyring()->save($entry);
			}
			$original->storage_path = $replacement->storage_path;
			$original->cipher_size = (int) $valid['cipher_size'];
			$original->cipher_hash = $valid['cipher_hash'];
			$original->save();
			// La session ne garde pas le blob : il appartient désormais au document.
			$replacement->delete();
			// Le rechiffrement solde les demandes en attente sur ce document (ged-chiffree-9).
			app(KeyringDeparture::class)->completeItems($original, $user);
		});
		Document::disk()->delete($oldPath);
		$original->load('links', 'keyring', 'owner');
		app(AuditLog::class)->record(AuditAction::DocumentRekeyed, $original, after: [
			'cipher_size' => $original->cipher_size,
			'cipher_hash' => $original->cipher_hash,
			'keyring' => $original->keyring->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
		], actor: $user);

		return new JsonResponse(['data' => $this->present($original, $user)]);
	}

	/**
	 * Écrit en flux le blob vérifié sur le disque « ged », puis efface la copie
	 * d'assemblage. Le disque « ged » lève une exception en cas d'échec
	 * (`throw`) : le document reste alors en cours de dépôt, purgé plus tard.
	 *
	 * @param string $path Chemin du blob, identique sur les deux disques.
	 * @return void
	 */
	private function publish(string $path): void
	{
		$staging = Document::stagingDisk();
		$source = $staging->readStream($path);
		if (! is_resource($source)) {
			abort(500);
		}
		try {
			Document::disk()->writeStream($path, $source);
		} finally {
			// Le SDK S3 peut fermer lui-même le flux après l'envoi.
			// @phpstan-ignore function.alreadyNarrowedType
			if (is_resource($source)) {
				fclose($source);
			}
		}
		$staging->delete($path);
	}

	/**
	 * Ajoute une partie à la fin du blob en cours d'assemblage, sur le disque
	 * local (la première crée le fichier).
	 *
	 * @param string $path Chemin du blob sur le disque d'assemblage.
	 * @param UploadedFile $part Partie reçue.
	 * @param bool $first Vrai pour la première partie.
	 * @return void
	 */
	private function append(string $path, UploadedFile $part, bool $first): void
	{
		$disk = Document::stagingDisk();
		$disk->makeDirectory(dirname($path));
		$target = fopen($disk->path($path), $first ? 'wb' : 'ab');
		$source = fopen((string) $part->getRealPath(), 'rb');
		if ($target === false || $source === false) {
			abort(500);
		}
		try {
			stream_copy_to_stream($source, $target);
		} finally {
			fclose($source);
			fclose($target);
		}
	}

	/**
	 * Représentation d'un document : métadonnées, liens et propriétaire.
	 *
	 * @param Document $document Document (liens et propriétaire chargés).
	 * @param User $user Utilisateur courant.
	 * @return array<string, mixed>
	 */
	private function present(Document $document, User $user): array
	{
		/** @var User|null $owner */
		$owner = $document->owner;
		$hasKey = $document->getAttribute('has_key');
		if ($document->getAttribute('keyword_list') === null) {
			self::loadGroupMetadata(collect([$document]));
		}

		return [
			'id' => $document->id,
			'test_id' => $document->test_id,
			'name' => $document->name,
			'mime' => $document->mime,
			'plain_size' => $document->plain_size,
			'cipher_size' => $document->cipher_size,
			'cipher_hash' => $document->cipher_hash,
			'schema_crypto' => $document->schema_crypto,
			'status' => $document->status->value,
			// Étiquette « Contenu potentiellement malveillant » (13.08).
			'potentially_malicious' => $document->potentially_malicious,
			'owner' => $owner?->name,
			// Versions (ged-chiffree-8) : identifiant commun, numéro, remplacée ou non.
			'group_id' => $document->groupId(),
			'version' => $document->version,
			'superseded' => $document->superseded_at !== null,
			// Métadonnées en clair, recherchables (décision du 2026-12-15).
			'keywords' => $document->getAttribute('keyword_list'),
			'comments_count' => $document->getAttribute('comments_count'),
			'links' => $document->links->map(fn (DocumentLink $link) => ['type' => $link->linkable_type, 'id' => $link->linkable_id])->all(),
			// Vrai si l'utilisateur courant a une entrée de trousseau (11.11 : ACL ET trousseau).
			'has_key' => $hasKey !== null ? (bool) $hasKey : $document->keyring()->where('user_id', $user->id)->exists(),
			'created_at' => $document->created_at->toIso8601ZuluString(),
		];
	}

	/**
	 * Utilisateur authentifié de la requête (routes protégées par Sanctum).
	 *
	 * @param Request $request Requête courante.
	 * @return User
	 */
	private function user(Request $request): User
	{
		/** @var User $user */
		$user = $request->user();

		return $user;
	}
}
