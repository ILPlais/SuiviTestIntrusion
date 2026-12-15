<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\ShareRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentAccess;
use App\Models\KeyringEntry;
use App\Models\PenetrationTest;
use App\Models\ShareRequest;
use App\Models\User;
use App\Policies\DocumentPolicy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Partage de CEK piloté par ACL (ged-chiffree-5, 11.11, 13.05).
 *
 * 1. Un chef de projet ou un administrateur accorde une ACL sur un document :
 *    le serveur l'enregistre et ouvre une demande de partage (l'affectation
 *    d'un membre ouvre de même un partage groupé de tout le test).
 * 2. Les détenteurs voient les demandes qu'ils peuvent servir dans l'encadré
 *    « Partages à traiter » de l'écran Documents (décision du 2026-12-14).
 * 3. Un détenteur vérifie l'empreinte de la clé du bénéficiaire hors bande et
 *    confirme : son navigateur chiffre la CEK pour lui, le serveur ajoute les
 *    entrées de trousseau sans voir la CEK ni toucher aux blobs.
 *
 * Tant que l'étape 3 n'est pas faite, le bénéficiaire voit le document sans
 * pouvoir le déchiffrer.
 */
class DocumentShareController extends Controller
{
	/**
	 * ACL du document et comptes auxquels l'ouvrir : comptes de l'organisation
	 * pouvant se connecter, hors équipe du test et hors ACL existantes ; avec
	 * le propriétaire et les détenteurs de la clé (transfert de propriété).
	 *
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function access(Document $document): JsonResponse
	{
		Gate::authorize('grantAccess', $document);
		/** @var PenetrationTest $test */
		$test = $document->test;

		$granted = DocumentAccess::query()->where('document_id', $document->id)->with('user')->get();
		$excluded = $granted->pluck('user_id')->merge($test->members()->pluck('user_id'))->map(fn ($id) => (int) $id)->all();
		$candidates = $this->tenantUsers($document)->reject(fn (User $user) => in_array($user->id, $excluded, true));

		return new JsonResponse(['data' => [
			'granted' => $granted->map(fn (DocumentAccess $access) => [
				'user_id' => $access->user_id,
				'name' => $access->user?->name,
				'has_key' => $document->keyring()->where('user_id', $access->user_id)->exists(),
			])->values()->all(),
			'candidates' => $candidates->map(fn (User $user) => ['user_id' => $user->id, 'name' => $user->name])->values()->all(),
			// Propriétaire et détenteurs : cibles du transfert de propriété (ged-chiffree-9).
			'owner_id' => $document->owner_id,
			'holders' => User::query()
				->whereIn('id', $document->keyring()->pluck('user_id'))
				->orderBy('name')
				->get()
				->map(fn (User $user) => ['user_id' => $user->id, 'name' => $user->name])->values()->all(),
		]]);
	}

	/**
	 * Accorde l'accès au document à un compte de l'organisation et ouvre une
	 * demande de partage de sa CEK.
	 *
	 * @param Request $request Requête portant `user_id`.
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function grant(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('grantAccess', $document);
		$valid = $request->validate(['user_id' => ['required', 'integer']]);
		// Même message pour un compte inconnu, étranger ou déjà autorisé : pas d'énumération.
		$beneficiary = $this->tenantUsers($document)->firstWhere('id', (int) $valid['user_id']);
		if (! $beneficiary instanceof User || DocumentPolicy::entitled($beneficiary, $document)) {
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_grantable')]]);
		}

		/** @var User $actor */
		$actor = $request->user();
		/** @var PenetrationTest $test */
		$test = $document->test;
		try {
			DB::transaction(function () use ($document, $beneficiary, $actor, $test): void {
				$access = new DocumentAccess(['user_id' => $beneficiary->id]);
				$access->tenant_id = $document->tenant_id;
				$access->document_id = $document->id;
				$access->granted_by = $actor->id;
				$access->save();
				ShareRequest::open($test, $document, $beneficiary, $actor);
			});
		} catch (UniqueConstraintViolationException) {
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_grantable')]]);
		}
		app(AuditLog::class)->record(AuditAction::DocumentAccessGranted, $document, after: ['user_id' => $beneficiary->id]);

		return new JsonResponse(['data' => ['user_id' => $beneficiary->id, 'name' => $beneficiary->name, 'has_key' => false]], 201);
	}

	/**
	 * Demandes de partage du test que l'utilisateur courant peut servir : il
	 * détient la CEK d'au moins un document qui manque au bénéficiaire. Chaque
	 * demande porte la clé publique du bénéficiaire, son empreinte, et pour
	 * chaque document l'entrée de trousseau du détenteur.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function pending(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('viewAny', [Document::class, $test]);
		/** @var User $holder */
		$holder = $request->user();

		$requests = ShareRequest::query()
			->where('test_id', $test->id)
			->where('status', ShareRequestStatus::Pending)
			->where('beneficiary_id', '!=', $holder->id)
			->with('beneficiary')
			->orderBy('created_at')
			->get()
			->map(fn (ShareRequest $share) => $this->presentForHolder($share, $holder))
			->filter()
			->values();

		return new JsonResponse(['data' => $requests->all()]);
	}

	/**
	 * Ajoute les entrées de trousseau chiffrées par le navigateur du détenteur
	 * pour le bénéficiaire ; la demande est close quand plus aucun document ne
	 * lui manque.
	 *
	 * @param Request $request Requête portant `entries` (document_id, pkesk).
	 * @param ShareRequest $shareRequest Demande résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function complete(Request $request, ShareRequest $shareRequest): JsonResponse
	{
		/** @var User $holder */
		$holder = $request->user();
		/** @var PenetrationTest $test */
		$test = $shareRequest->test;
		Gate::authorize('viewAny', [Document::class, $test]);
		abort_if($shareRequest->status !== ShareRequestStatus::Pending, 409);

		$valid = $request->validate([
			'entries' => ['required', 'array', 'min:1', 'max:500'],
			'entries.*.document_id' => ['required', 'string', 'size:26', 'distinct'],
			'entries.*.pkesk' => ['required', 'string', 'max:2048', 'regex:/^[A-Za-z0-9+\/]+={0,2}$/'],
		]);

		/** @var User $beneficiary */
		$beneficiary = $shareRequest->beneficiary;
		$missing = $shareRequest->missingDocuments()->keyBy('id');
		$held = KeyringEntry::query()->where('user_id', $holder->id)->whereIn('document_id', $missing->keys())->pluck('document_id')->all();
		foreach ($valid['entries'] as $entry) {
			/** @var Document|null $document */
			$document = $missing->get($entry['document_id']);
			// Seul un détenteur partage, et seulement à un compte qui a droit au document.
			if ($document === null || ! in_array($document->id, $held, true) || ! DocumentPolicy::entitled($beneficiary, $document)) {
				throw ValidationException::withMessages(['entries' => [__('validation.custom.entries.not_shareable')]]);
			}
		}

		DB::transaction(function () use ($valid, $missing, $beneficiary, $holder, $shareRequest): void {
			foreach ($valid['entries'] as $item) {
				/** @var Document $document */
				$document = $missing->get($item['document_id']);
				$entry = new KeyringEntry(['user_id' => $beneficiary->id, 'pkesk' => $item['pkesk']]);
				$entry->tenant_id = $document->tenant_id;
				$entry->created_by = $holder->id;
				$document->keyring()->save($entry);
				app(AuditLog::class)->record(AuditAction::DocumentShared, $document, after: ['user_id' => $beneficiary->id, 'share_request' => $shareRequest->id]);
			}
			if ($shareRequest->missingDocuments()->isEmpty()) {
				$shareRequest->status = ShareRequestStatus::Done;
				$shareRequest->completed_by = $holder->id;
				$shareRequest->completed_at = now();
				$shareRequest->save();
			}
		});

		return new JsonResponse(['data' => [
			'status' => $shareRequest->status->value,
			'remaining' => $shareRequest->missingDocuments()->count(),
		]]);
	}

	/**
	 * Demande telle que la voit un détenteur, ou null s'il ne peut rien en servir.
	 *
	 * @param ShareRequest $share Demande en attente.
	 * @param User $holder Détenteur courant.
	 * @return array<string, mixed>|null
	 */
	private function presentForHolder(ShareRequest $share, User $holder): ?array
	{
		$missing = $share->missingDocuments();
		$entries = KeyringEntry::query()->where('user_id', $holder->id)->whereIn('document_id', $missing->pluck('id'))->get()->keyBy('document_id');
		/** @var User $beneficiary */
		$beneficiary = $share->beneficiary;
		// Rien à servir, ou bénéficiaire sans clé publique (coffre pas encore créé).
		if ($entries->isEmpty() || $beneficiary->public_key === null) {
			return null;
		}

		return [
			'id' => $share->id,
			'scope' => $share->document_id === null ? 'test' : 'document',
			'beneficiary' => [
				'user_id' => $beneficiary->id,
				'name' => $beneficiary->name,
				'public_key' => $beneficiary->public_key,
				'key_fingerprint' => $beneficiary->key_fingerprint,
			],
			'documents' => $missing->filter(fn (Document $document) => $entries->has($document->id))->map(fn (Document $document) => [
				'id' => $document->id,
				'name' => $document->name,
				'schema_crypto' => $document->schema_crypto,
				'pkesk' => $entries->get($document->id)?->pkesk,
			])->values()->all(),
			'created_at' => $share->created_at?->toIso8601ZuluString(),
		];
	}

	/**
	 * Comptes de l'organisation du document qui peuvent se connecter.
	 *
	 * @param Document $document Document visé.
	 * @return Collection<int, User>
	 */
	private function tenantUsers(Document $document): Collection
	{
		return User::query()
			->whereHas('tenants', fn ($query) => $query->whereKey($document->tenant_id))
			->orderBy('name')
			->get()
			->filter(fn (User $user) => $user->canSignIn())
			->values();
	}
}
