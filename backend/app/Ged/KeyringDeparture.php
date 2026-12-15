<?php

namespace App\Ged;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ReencryptionReason;
use App\Enums\ShareRequestStatus;
use App\Enums\TenantRole;
use App\Enums\TestStatus;
use App\Models\Document;
use App\Models\DocumentAccess;
use App\Models\KeyringEntry;
use App\Models\PenetrationTest;
use App\Models\ReencryptionItem;
use App\Models\ReencryptionRequest;
use App\Models\ShareRequest;
use App\Models\TestMember;
use App\Models\User;
use App\Tenancy\TenantAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Départ d'un détenteur des contenus chiffrés (ged-chiffree-9, 11.11, 13.05).
 *
 * Portée : tout le compte (suppression, incident), un test (désaffectation)
 * ou une organisation (retrait du tenant). Le départ :
 *
 * 1. retire côté serveur, sans navigateur, les entrées de trousseau, les ACL
 *    et les demandes de partage du compte (révocation douce) ;
 * 2. transfère la propriété de ses documents au chef de projet du test ;
 * 3. pour chaque test ouvert (Planifié, En cours, Terminé), ouvre une demande
 *    de rechiffrement groupée des documents qui gardent un détenteur ; un
 *    test validé reste en révocation douce (limite affichée avant confirmation).
 *
 * Un document dont le partant est le seul détenteur devient illisible : les
 * écrans le listent avant de confirmer, et le proposent à la purge.
 *
 * Toutes les lectures se font hors du filtre d'organisation : l'opérateur
 * (administrateur, chef de projet) agit au nom de l'instance.
 */
final class KeyringDeparture
{
	/**
	 * Reçoit le journal d'audit.
	 *
	 * @param AuditLog $audit Journal d'audit.
	 */
	public function __construct(private readonly AuditLog $audit)
	{
	}

	/**
	 * Documents prêts dont le compte est le seul détenteur, dans la portée.
	 *
	 * @param User $user Compte partant.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return Collection<int, Document>
	 */
	public function soleHolderDocuments(User $user, ?string $testId = null, ?string $tenantId = null): Collection
	{
		return TenantAccess::withoutRestriction(fn () => $this->scope($testId, $tenantId)
			->whereHas('keyring', fn (Builder $query) => $query->where('user_id', $user->id))
			->whereDoesntHave('keyring', fn (Builder $query) => $query->where('user_id', '!=', $user->id))
			->with('test')
			->orderBy('created_at')
			->get());
	}

	/**
	 * Exige la confirmation explicite si le départ rend des documents
	 * illisibles (dernier détenteur, 11.11).
	 *
	 * @param bool $confirmed Valeur de `confirm_last_holder`.
	 * @param User $user Compte partant.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return void
	 *
	 * @throws ValidationException
	 */
	public function confirmLastHolder(bool $confirmed, User $user, ?string $testId = null, ?string $tenantId = null): void
	{
		if (! $confirmed && $this->soleHolderDocuments($user, $testId, $tenantId)->isNotEmpty()) {
			throw ValidationException::withMessages(['confirm_last_holder' => [__('validation.custom.confirm_last_holder.required')]]);
		}
	}

	/**
	 * Tests ouverts dont des documents garderont un détenteur après le départ :
	 * ils recevront une demande de rechiffrement.
	 *
	 * @param User $user Compte partant.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return array{open: int, validated: int} Nombre de tests ouverts et validés concernés.
	 */
	public function affectedTests(User $user, ?string $testId = null, ?string $tenantId = null): array
	{
		/** @var Collection<int, Document> $documents */
		$documents = TenantAccess::withoutRestriction(fn () => $this->scope($testId, $tenantId)
			->whereHas('keyring', fn (Builder $query) => $query->where('user_id', $user->id))
			->whereHas('keyring', fn (Builder $query) => $query->where('user_id', '!=', $user->id))
			->with('test')
			->get());
		$tests = $documents->map(fn (Document $document) => $document->test)->filter()->unique('id');

		return [
			'open' => $tests->filter(fn (PenetrationTest $test) => $test->status !== TestStatus::Validated)->count(),
			'validated' => $tests->filter(fn (PenetrationTest $test) => $test->status === TestStatus::Validated)->count(),
		];
	}

	/**
	 * Applique le départ dans la portée donnée.
	 *
	 * @param User $user Compte partant.
	 * @param ReencryptionReason $reason Raison du départ.
	 * @param User $actor Opérateur.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return void
	 */
	public function leave(User $user, ReencryptionReason $reason, User $actor, ?string $testId = null, ?string $tenantId = null): void
	{
		TenantAccess::withoutRestriction(function () use ($user, $reason, $actor, $testId, $tenantId): void {
			DB::transaction(function () use ($user, $reason, $actor, $testId, $tenantId): void {
				$inScope = $this->scope($testId, $tenantId)->pluck('id');
				$held = KeyringEntry::query()->where('user_id', $user->id)->whereIn('document_id', $inScope)->pluck('document_id');

				// Révocation douce, sans navigateur : entrées, ACL et demandes de partage.
				KeyringEntry::query()->where('user_id', $user->id)->whereIn('document_id', $inScope)->delete();
				DocumentAccess::query()->where('user_id', $user->id)->whereIn('document_id', $inScope)->delete();
				ShareRequest::query()
					->where('beneficiary_id', $user->id)
					->where('status', ShareRequestStatus::Pending)
					->when($testId !== null, fn (Builder $query) => $query->where('test_id', $testId))
					->when($tenantId !== null, fn (Builder $query) => $query->where('tenant_id', $tenantId))
					->delete();
				$this->transferOwnership($user, $actor, $testId, $tenantId);

				// Documents qui gardent un détenteur, groupés par test.
				$documents = Document::query()->whereIn('id', $held)->whereHas('keyring')->with('test')->get();
				foreach ($documents->groupBy('test_id') as $group) {
					/** @var Document $first */
					$first = $group->first();
					/** @var PenetrationTest $test */
					$test = $first->test;
					// Incident : révocation forte aussitôt, tests validés compris (11.11).
					$this->requestReencryption($test, $group, $reason, $actor, $user, $reason === ReencryptionReason::Incident ? true : null);
				}
			});
		});
	}

	/**
	 * Transfère la propriété des documents du compte au chef de projet de
	 * chaque test (désactivation, départ). Sans autre chef de projet actif dans
	 * l'équipe, la propriété ne change pas : l'administrateur en désigne un.
	 *
	 * @param User $user Propriétaire partant.
	 * @param User $actor Opérateur.
	 * @param string|null $testId Test de la portée, ou null.
	 * @param string|null $tenantId Organisation de la portée, ou null.
	 * @return int Nombre de documents transférés.
	 */
	public function transferOwnership(User $user, User $actor, ?string $testId = null, ?string $tenantId = null): int
	{
		return TenantAccess::withoutRestriction(function () use ($user, $actor, $testId, $tenantId): int {
			$transferred = 0;
			$documents = $this->scope($testId, $tenantId)->where('owner_id', $user->id)->with('test')->get();
			foreach ($documents as $document) {
				/** @var PenetrationTest $test */
				$test = $document->test;
				$manager = $this->manager($test, $user);
				if (! $manager instanceof User) {
					continue;
				}
				$document->owner_id = $manager->id;
				$document->save();
				$this->audit->record(AuditAction::OwnershipTransferred, $document, before: ['owner_id' => $user->id], after: ['owner_id' => $manager->id, 'reason' => 'departure'], actor: $actor);
				$transferred++;
			}

			return $transferred;
		});
	}

	/**
	 * Ouvre une demande de rechiffrement pour les documents d'un test, ou, pour
	 * un test validé, se contente de tracer la révocation douce.
	 *
	 * @param PenetrationTest $test Test concerné.
	 * @param Collection<int, Document> $documents Documents à rechiffrer.
	 * @param ReencryptionReason $reason Raison.
	 * @param User $actor Opérateur.
	 * @param User|null $departed Compte parti, ou dont l'accès est révoqué.
	 * @param bool|null $strong Mode imposé (révocation manuelle), ou null pour le déduire du statut du test.
	 * @return ReencryptionRequest|null La demande, ou null en révocation douce.
	 */
	public function requestReencryption(PenetrationTest $test, Collection $documents, ReencryptionReason $reason, User $actor, ?User $departed, ?bool $strong = null): ?ReencryptionRequest
	{
		$strong ??= $test->status !== TestStatus::Validated;
		$this->audit->record(AuditAction::ReencryptionRequested, $test, after: [
			'user_id' => $departed?->id,
			'reason' => $reason->value,
			'mode' => $strong ? 'strong' : 'soft',
			'documents' => $documents->pluck('id')->sort()->values()->all(),
		], actor: $actor);
		if (! $strong) {
			return null;
		}

		$request = new ReencryptionRequest();
		$request->tenant_id = $test->tenant_id;
		$request->test_id = $test->id;
		$request->departed_user_id = $departed?->id;
		$request->reason = $reason;
		$request->status = ShareRequestStatus::Pending;
		$request->requested_by = $actor->id;
		$request->save();
		foreach ($documents as $document) {
			$item = new ReencryptionItem();
			$item->tenant_id = $test->tenant_id;
			$item->document_id = $document->id;
			$request->items()->save($item);
		}

		return $request;
	}

	/**
	 * Marque comme faits les rechiffrements en attente d'un document, après la
	 * finalisation d'une session de remplacement ; une demande dont tous les
	 * documents sont faits est close.
	 *
	 * @param Document $document Document rechiffré.
	 * @param User $holder Détenteur qui a rechiffré.
	 * @return void
	 */
	public function completeItems(Document $document, User $holder): void
	{
		TenantAccess::withoutRestriction(function () use ($document, $holder): void {
			$items = ReencryptionItem::query()->where('document_id', $document->id)->whereNull('completed_at')->get();
			foreach ($items as $item) {
				$item->completed_at = now();
				$item->completed_by = $holder->id;
				$item->save();
				/** @var ReencryptionRequest $request */
				$request = $item->request;
				if ($request->status === ShareRequestStatus::Pending && ! $request->items()->whereNull('completed_at')->exists()) {
					$request->status = ShareRequestStatus::Done;
					$request->completed_at = now();
					$request->save();
				}
			}
		});
	}

	/**
	 * Relance les demandes en attente depuis plus de 24 h (création ou
	 * dernière relance) : le compteur monte, la demande s'ouvre à tous les
	 * détenteurs et apparaît en retard dans l'avancement du chef de projet.
	 *
	 * @return int Nombre de demandes relancées.
	 */
	public function remind(): int
	{
		return TenantAccess::withoutRestriction(function (): int {
			$threshold = now()->subDay();
			$due = ReencryptionRequest::query()
				->where('status', ShareRequestStatus::Pending)
				->where(fn (Builder $query) => $query
					->where('reminded_at', '<=', $threshold)
					->orWhere(fn (Builder $never) => $never->whereNull('reminded_at')->where('created_at', '<=', $threshold)))
				->get();
			foreach ($due as $request) {
				$request->reminders++;
				$request->reminded_at = now();
				$request->save();
			}

			return $due->count();
		});
	}

	/**
	 * Chef de projet actif de l'équipe du test, autre que le partant.
	 *
	 * @param PenetrationTest $test Test concerné.
	 * @param User $excluded Compte partant.
	 * @return User|null
	 */
	public function manager(PenetrationTest $test, User $excluded): ?User
	{
		$candidates = TestMember::query()
			->where('test_id', $test->id)
			->where('role', TenantRole::ProjectManager)
			->where('user_id', '!=', $excluded->id)
			->orderBy('id')
			->pluck('user_id');

		return User::query()->whereIn('id', $candidates)->orderBy('id')->get()->first(fn (User $user) => $user->canSignIn());
	}

	/**
	 * Documents prêts de la portée.
	 *
	 * @param string|null $testId Test, ou null.
	 * @param string|null $tenantId Organisation, ou null.
	 * @return Builder<Document>
	 */
	private function scope(?string $testId, ?string $tenantId): Builder
	{
		return Document::query()
			->where('status', DocumentStatus::Ready)
			->when($testId !== null, fn (Builder $query) => $query->where('test_id', $testId))
			->when($tenantId !== null, fn (Builder $query) => $query->where('tenant_id', $tenantId));
	}
}
