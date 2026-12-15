<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ReencryptionReason;
use App\Enums\TenantRole;
use App\Ged\KeyringDeparture;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\PenetrationTest;
use App\Models\ShareRequest;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Équipe d'un test (engagement-9, 13.05) : liste, candidats, affectation et
 * désaffectation.
 *
 * L'équipe se lit par tous ceux qui voient le test : le navigateur de l'auteur
 * d'une preuve y prend les clés publiques et les empreintes pour chiffrer la CEK
 * de chaque membre (ged-chiffree-3). Seuls le chef de projet de l'organisation
 * et l'administrateur d'instance la modifient (Gate « update » du test). Le
 * client final n'est jamais affectable : il n'est pas détenteur des CEK.
 */
class TestMemberController extends Controller
{
	/**
	 * Rôles d'organisation affectables à l'équipe d'un test.
	 *
	 * @var list<TenantRole>
	 */
	private const ASSIGNABLE = [TenantRole::ProjectManager, TenantRole::Tester];

	/**
	 * Équipe du test, avec les clés publiques et empreintes de ses membres.
	 *
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(PenetrationTest $test): JsonResponse
	{
		$members = $test->members()->with('user')->orderBy('created_at')->orderBy('id')->get();

		return new JsonResponse(['data' => $members->map(fn (TestMember $member) => $this->present($member))->all()]);
	}

	/**
	 * Chefs de projet et testeurs de l'organisation du test pas encore affectés.
	 *
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function candidates(PenetrationTest $test): JsonResponse
	{
		Gate::authorize('update', $test);

		$current = $test->members()->pluck('user_id')->all();
		$candidates = $this->assignableUsers($test)
			->reject(fn (User $user) => in_array($user->id, $current, true))
			->sortBy('name')
			->values()
			->map(fn (User $user) => [
				'user_id' => $user->id,
				'name' => $user->name,
				'role' => $this->pivotRole($user)->value,
				'key_fingerprint' => $user->key_fingerprint,
			]);

		return new JsonResponse(['data' => $candidates->all()]);
	}

	/**
	 * Affecte un chef de projet ou un testeur de l'organisation au test.
	 *
	 * @param Request $request Requête portant `user_id`.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('update', $test);

		$valid = $request->validate(['user_id' => ['required', 'integer']]);
		// Même message pour un compte inconnu, étranger, client ou déjà affecté :
		// la réponse ne doit pas permettre d'énumérer les comptes (14.01).
		$user = $this->assignableUsers($test)->firstWhere('id', (int) $valid['user_id']);
		if (! $user instanceof User || $test->members()->where('user_id', $user->id)->exists()) {
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_assignable')]]);
		}

		/** @var User $actor */
		$actor = $request->user();
		$member = new TestMember(['user_id' => $user->id, 'role' => $this->pivotRole($user)]);
		$member->tenant_id = $test->tenant_id;
		$member->added_by = $actor->id;
		try {
			$test->members()->save($member);
		} catch (UniqueConstraintViolationException) {
			// Deux affectations simultanées : la contrainte de la base départage.
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_assignable')]]);
		}
		app(AuditLog::class)->record(AuditAction::TestMemberAdded, $test, after: ['user_id' => $user->id, 'role' => $member->role->value]);
		// Partage groupé (ged-chiffree-5, 13.05) : une seule demande pour tous les
		// documents déjà déposés, confirmée dans le navigateur d'un détenteur.
		if (Document::query()->where('test_id', $test->id)->where('status', DocumentStatus::Ready)->exists()) {
			ShareRequest::open($test, null, $user, $actor);
		}

		return new JsonResponse(['data' => $this->present($member->setRelation('user', $user))], 201);
	}

	/**
	 * Retire un membre de l'équipe : ses entrées de trousseau du test sont
	 * retirées et un rechiffrement demandé si le test est ouvert
	 * (ged-chiffree-9) ; `confirm_last_holder` est exigé s'il est le dernier
	 * détenteur de documents du test.
	 *
	 * @param Request $request Requête portant `confirm_last_holder`.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @param int $user Identifiant du compte à retirer.
	 * @return JsonResponse
	 */
	public function destroy(Request $request, PenetrationTest $test, int $user): JsonResponse
	{
		Gate::authorize('update', $test);

		$member = $test->members()->where('user_id', $user)->with('user')->firstOrFail();
		/** @var User $account */
		$account = $member->user;
		$departure = app(KeyringDeparture::class);
		$departure->confirmLastHolder($request->boolean('confirm_last_holder'), $account, testId: $test->id);
		/** @var User $actor */
		$actor = $request->user();
		DB::transaction(function () use ($member, $account, $actor, $test, $departure): void {
			$member->delete();
			$departure->leave($account, ReencryptionReason::Unassigned, $actor, testId: $test->id);
		});
		app(AuditLog::class)->record(AuditAction::TestMemberRemoved, $test, before: ['user_id' => $member->user_id, 'role' => $member->role->value]);

		return new JsonResponse(null, 204);
	}

	/**
	 * Comptes affectables : chefs de projet et testeurs de l'organisation du test,
	 * en état de se connecter.
	 *
	 * @param PenetrationTest $test Test visé.
	 * @return Collection<int, User>
	 */
	private function assignableUsers(PenetrationTest $test): Collection
	{
		/** @var Tenant $tenant */
		$tenant = $test->tenant;

		return $tenant->users()
			->wherePivotIn('role', array_map(fn (TenantRole $role) => $role->value, self::ASSIGNABLE))
			->get()
			->filter(fn (User $user) => $user->canSignIn())
			->values();
	}

	/**
	 * Rôle d'organisation lu sur le pivot chargé par assignableUsers().
	 *
	 * @param User $user Compte chargé avec son pivot.
	 * @return TenantRole
	 */
	private function pivotRole(User $user): TenantRole
	{
		/** @var Pivot $pivot */
		$pivot = $user->getRelation('pivot');

		return TenantRole::from((string) $pivot->getAttribute('role'));
	}

	/**
	 * Représentation d'un membre : nom, rôle, clé publique et empreinte.
	 *
	 * @param TestMember $member Membre, compte chargé.
	 * @return array<string, mixed>
	 */
	private function present(TestMember $member): array
	{
		/** @var User $user */
		$user = $member->user;

		return [
			'user_id' => $user->id,
			'name' => $user->name,
			'role' => $member->role->value,
			// Clé publique et empreinte : le navigateur chiffre la CEK pour chaque membre ;
			// l'empreinte se vérifie hors bande (11.11, Points de vigilance). Null sans coffre.
			'public_key' => $user->public_key,
			'key_fingerprint' => $user->key_fingerprint,
		];
	}
}
