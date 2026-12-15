<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ReencryptionReason;
use App\Enums\ShareRequestStatus;
use App\Ged\KeyringDeparture;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\PenetrationTest;
use App\Models\ReencryptionItem;
use App\Models\ReencryptionRequest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use App\Tenancy\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Départ d'un utilisateur : impact, retrait d'une organisation, propriété et
 * purge des documents (ged-chiffree-9, 11.11, 13.05).
 *
 * Avant toute suppression, désaffectation ou retrait, les écrans lisent
 * l'impact : documents dont le partant est le seul détenteur (illisibles
 * après son départ, proposés à la purge) et tests concernés (rechiffrement
 * pour les tests ouverts, révocation douce seule pour les tests validés).
 * L'opération elle-même exige alors `confirm_last_holder`.
 */
class DepartureController extends Controller
{
	/**
	 * Reçoit le service de départ et le journal d'audit.
	 *
	 * @param KeyringDeparture $departure Départ des détenteurs.
	 * @param AuditLog $audit Journal d'audit.
	 */
	public function __construct(private readonly KeyringDeparture $departure, private readonly AuditLog $audit)
	{
	}

	/**
	 * Impact de la suppression d'un compte (administrateur d'instance).
	 *
	 * @param User $user Compte visé.
	 * @return JsonResponse
	 */
	public function userImpact(User $user): JsonResponse
	{
		Gate::authorize('manage-users');

		return new JsonResponse(['data' => $this->impact($user)]);
	}

	/**
	 * Impact de la désaffectation d'un membre de l'équipe d'un test.
	 *
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @param int $user Identifiant du membre.
	 * @return JsonResponse
	 */
	public function memberImpact(PenetrationTest $test, int $user): JsonResponse
	{
		Gate::authorize('update', $test);
		$member = $test->members()->where('user_id', $user)->with('user')->firstOrFail();
		/** @var User $account */
		$account = $member->user;

		return new JsonResponse(['data' => $this->impact($account, testId: $test->id)]);
	}

	/**
	 * Impact du retrait d'un compte d'une organisation (administrateur).
	 *
	 * @param Tenant $tenant Organisation.
	 * @param User $user Compte rattaché.
	 * @return JsonResponse
	 */
	public function tenantMemberImpact(Tenant $tenant, User $user): JsonResponse
	{
		Gate::authorize('manage-users');
		abort_unless($user->tenants()->whereKey($tenant->id)->exists(), 404);

		return new JsonResponse(['data' => $this->impact($user, tenantId: $tenant->id)]);
	}

	/**
	 * Retire un compte d'une organisation : rattachement et appartenances aux
	 * équipes de ses tests supprimés, puis départ limité à l'organisation.
	 *
	 * @param Request $request Requête portant `confirm_last_holder` si nécessaire.
	 * @param Tenant $tenant Organisation.
	 * @param User $user Compte rattaché.
	 * @return JsonResponse
	 */
	public function removeTenantMember(Request $request, Tenant $tenant, User $user): JsonResponse
	{
		Gate::authorize('manage-users');
		abort_unless($user->tenants()->whereKey($tenant->id)->exists(), 404);
		$this->departure->confirmLastHolder($request->boolean('confirm_last_holder'), $user, tenantId: $tenant->id);
		/** @var User $actor */
		$actor = $request->user();

		DB::transaction(function () use ($tenant, $user, $actor): void {
			$this->departure->leave($user, ReencryptionReason::TenantRemoved, $actor, tenantId: $tenant->id);
			TenantAccess::withoutRestriction(fn () => TestMember::query()
				->where('tenant_id', $tenant->id)
				->where('user_id', $user->id)
				->delete());
			$user->tenants()->detach($tenant->id);
		});
		$this->audit->record(AuditAction::TenantMemberRemoved, $tenant, before: ['user_id' => $user->id]);

		return new JsonResponse(null, 204);
	}

	/**
	 * Documents du test dont un seul compte détient la CEK : liste de
	 * surveillance du chef de projet (11.11).
	 *
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function soleHolders(PenetrationTest $test): JsonResponse
	{
		Gate::authorize('supervise', [Document::class, $test]);

		$documents = Document::query()
			->where('test_id', $test->id)
			->where('status', DocumentStatus::Ready)
			->has('keyring', '=', 1)
			->with('keyring', 'owner')
			->orderBy('created_at')
			->get();
		$holders = User::query()->whereIn('id', $documents->flatMap(fn (Document $document) => $document->keyring->pluck('user_id')))->get()->keyBy('id');

		return new JsonResponse(['data' => $documents->map(fn (Document $document) => [
			'id' => $document->id,
			'name' => $document->name,
			'owner' => $document->owner?->name,
			'holder' => $holders->get((int) $document->keyring->first()?->user_id)?->name,
		])->values()->all()]);
	}

	/**
	 * Transfère manuellement la propriété d'un document à un autre détenteur.
	 *
	 * @param Request $request Requête portant `user_id`.
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function transfer(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('transfer', $document);
		$valid = $request->validate(['user_id' => ['required', 'integer']]);
		$target = (int) $valid['user_id'];
		// La cible doit détenir la CEK : le propriétaire répond du rechiffrement.
		if ($target === $document->owner_id || ! $document->keyring()->where('user_id', $target)->exists()) {
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_holder')]]);
		}

		$before = $document->owner_id;
		$document->owner_id = $target;
		$document->save();
		$this->audit->record(AuditAction::OwnershipTransferred, $document, before: ['owner_id' => $before], after: ['owner_id' => $target, 'reason' => 'manual']);

		return new JsonResponse(['data' => ['id' => $document->id, 'owner_id' => $target]]);
	}

	/**
	 * Purge un document : blob, sessions de remplacement, trousseau, liens et
	 * ACL effacés ; les demandes de rechiffrement vidées sont closes.
	 *
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function purge(Document $document): JsonResponse
	{
		Gate::authorize('purge', $document);
		$before = ['name' => $document->name, 'cipher_hash' => $document->cipher_hash, 'owner_id' => $document->owner_id];

		$requestIds = ReencryptionItem::query()->where('document_id', $document->id)->pluck('request_id');
		$sessions = Document::query()->where('replaces_id', $document->id)->get();
		DB::transaction(function () use ($document, $sessions, $requestIds): void {
			$sessions->each(fn (Document $session) => $session->delete());
			$document->delete();
			$this->closeEmptyRequests($requestIds);
		});
		// Les blobs ne s'effacent qu'une fois les lignes supprimées : un échec
		// laisse un fichier orphelin, jamais un document sans blob.
		$sessions->each(fn (Document $session) => $session->deleteBlob());
		$document->deleteBlob();
		$this->audit->record(AuditAction::DocumentPurged, $document, before: $before);

		return new JsonResponse(null, 204);
	}

	/**
	 * Impact d'un départ dans une portée.
	 *
	 * @param User $user Compte partant.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return array{sole_holder_documents: list<array<string, mixed>>, tests: array{open: int, validated: int}}
	 */
	private function impact(User $user, ?string $testId = null, ?string $tenantId = null): array
	{
		return [
			'sole_holder_documents' => $this->departure->soleHolderDocuments($user, $testId, $tenantId)
				->map(fn (Document $document) => [
					'id' => $document->id,
					'name' => $document->name,
					'test_id' => $document->test_id,
					'test' => $document->test?->title,
				])->values()->all(),
			'tests' => $this->departure->affectedTests($user, $testId, $tenantId),
		];
	}

	/**
	 * Clôt les demandes de rechiffrement qui n'ont plus d'élément en attente.
	 *
	 * @param Collection<int, string> $requestIds Demandes touchées.
	 * @return void
	 */
	private function closeEmptyRequests(Collection $requestIds): void
	{
		ReencryptionRequest::query()
			->whereIn('id', $requestIds)
			->where('status', ShareRequestStatus::Pending)
			->whereDoesntHave('items', fn ($query) => $query->whereNull('completed_at'))
			->update(['status' => ShareRequestStatus::Done, 'completed_at' => now()]);
	}
}
