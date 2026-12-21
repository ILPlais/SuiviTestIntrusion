<?php

namespace App\Models;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\PhaseCode;
use App\Enums\ScopeModule;
use App\Enums\ScopeObjectType;
use App\Enums\TaskStatus;
use App\Enums\TenantRole;
use App\Enums\TestExposure;
use App\Enums\TestStatus;
use App\Enums\TestType;
use App\History\RecordsChangeHistory;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantScope;
use Database\Factories\PenetrationTestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Test d'intrusion commandé par une organisation cliente (engagement-2, 11.05,
 * 11.08, 14.01), table `tests`.
 *
 * Le modèle s'appelle PenetrationTest pour ne pas se confondre avec les tests
 * automatisés de l'application. Le statut n'est pas modifiable en masse : il ne
 * change que par changeStatus(), qui inscrit chaque transition dans
 * l'historique ; un test naît « Planifié » avec ses cinq phases et son auteur
 * dans son équipe (open()).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $reference
 * @property string $title
 * @property TestType $type
 * @property TestExposure $exposure
 * @property TestStatus $status
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $planned_start
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $planned_end
 * @property int|null $created_by
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $done_at Premier passage en Terminé (rétention, ged-chiffree-8).
 * @property string|null $network_diagram Source Mermaid du diagramme du réseau (engagement-6), rendue dans le navigateur seulement.
 * @property int $last_objective_number Dernier numéro d'objectif attribué (engagement-6), jamais réattribué.
 * @property list<string>|null $scope_modules Sous-modules du périmètre activés en plus du réseau (engagement-7).
 * @property int $last_task_number Dernier numéro de tâche attribué (deroulement-1), jamais réattribué.
 * @property int $last_execution_number Dernier numéro d'exécution d'outil attribué (deroulement-6), jamais réattribué.
 */
#[Fillable(['tenant_id', 'reference', 'title', 'type', 'exposure', 'planned_start', 'planned_end'])]
class PenetrationTest extends Model
{
	use BelongsToTenant;
	use RecordsChangeHistory;
	/** @use HasFactory<PenetrationTestFactory> */
	use HasFactory;
	use HasUlids;

	/**
	 * Table définie par 14.01.
	 *
	 * @var string
	 */
	protected $table = 'tests';

	/**
	 * Crée un test « Planifié », ses cinq phases par défaut et la première entrée de
	 * son historique, en une seule transaction.
	 *
	 * @param array<string, mixed> $attributes Champs de la fiche (organisation comprise).
	 * @param User $author Chef de projet ou administrateur qui crée le test.
	 * @return self
	 */
	public static function open(array $attributes, User $author): self
	{
		return DB::transaction(function () use ($attributes, $author): self {
			$test = new self($attributes);
			$test->status = TestStatus::Planned;
			$test->created_by = $author->id;
			$test->save();

			foreach (PhaseCode::defaults() as $position => $code) {
				$phase = new Phase(['code' => $code, 'position' => $position + 1]);
				$phase->tenant_id = $test->tenant_id;
				$test->phases()->save($phase);
			}

			$test->recordStatusChange(null, TestStatus::Planned, $author, null);

			// L'auteur ouvre l'équipe du test (engagement-9, 13.05) : il détiendra les CEK
			// de ses contenus chiffrés. Un administrateur d'instance y est chef de projet.
			$role = $author->roleIn($test->tenant_id) === TenantRole::Tester ? TenantRole::Tester : TenantRole::ProjectManager;
			$member = new TestMember(['user_id' => $author->id, 'role' => $role]);
			$member->tenant_id = $test->tenant_id;
			$member->added_by = $author->id;
			$test->members()->save($member);

			return $test;
		});
	}

	/**
	 * Change le statut et trace la transition ; toutes les transitions sont
	 * permises (décision du 2026-11-22), sauf vers le statut courant.
	 *
	 * La ligne est relue verrouillée dans la transaction : deux changements
	 * simultanés s'enchaînent, et chacun inscrit le vrai statut de départ.
	 *
	 * @param TestStatus $status Nouveau statut.
	 * @param User $author Auteur du changement.
	 * @param string|null $comment Commentaire facultatif (motif d'un retour, par exemple).
	 * @return bool Faux si le test avait déjà ce statut (rien n'est écrit).
	 */
	public function changeStatus(TestStatus $status, User $author, ?string $comment): bool
	{
		return DB::transaction(function () use ($status, $author, $comment): bool {
			$locked = static::query()->lockForUpdate()->findOrFail($this->id);
			$previous = $locked->status;
			if ($previous === $status) {
				$this->status = $previous;

				return false;
			}

			$this->status = $status;
			// Le premier passage en Terminé date la fin du test, à défaut de fin prévue (rétention).
			if ($status === TestStatus::Done && $this->done_at === null) {
				$this->done_at = now();
			}
			$this->save();
			$this->recordStatusChange($previous, $status, $author, $comment);
			// Même transaction que l'historique : le journal d'audit (identite-6) ne
			// peut pas diverger de test_status_changes.
			app(AuditLog::class)->record(AuditAction::TestStatusChanged, $this, ['status' => $previous->value], ['status' => $status->value, 'comment' => $comment], $author);

			return true;
		});
	}

	/**
	 * Échéance de rétention des preuves (ged-chiffree-8, 11.11) : fin prévue du
	 * test, à défaut son passage en Terminé, plus la durée de l'organisation
	 * (24 mois par défaut). Null tant que la fin du test n'est pas connue.
	 *
	 * @return \Carbon\CarbonInterface|null
	 */
	public function retentionUntil(): ?\Carbon\CarbonInterface
	{
		$end = $this->planned_end ?? $this->done_at;
		if ($end === null) {
			return null;
		}
		$months = (int) (Tenant::query()->withoutGlobalScope(TenantScope::class)->whereKey($this->tenant_id)->value('retention_months') ?? 24);

		return $end->copy()->addMonthsNoOverflow($months);
	}

	/**
	 * Inscrit une entrée dans l'historique des statuts.
	 *
	 * @param TestStatus|null $from Statut précédent ; null à la création.
	 * @param TestStatus $to Nouveau statut.
	 * @param User $author Auteur du changement.
	 * @param string|null $comment Commentaire facultatif.
	 * @return void
	 */
	private function recordStatusChange(?TestStatus $from, TestStatus $to, User $author, ?string $comment): void
	{
		$change = new TestStatusChange(['from_status' => $from, 'to_status' => $to, 'comment' => $comment]);
		$change->tenant_id = $this->tenant_id;
		$change->user_id = $author->id;
		$this->statusChanges()->save($change);
	}

	/**
	 * Phases du test, dans l'ordre de déroulement.
	 *
	 * @return HasMany<Phase, $this>
	 */
	public function phases(): HasMany
	{
		return $this->hasMany(Phase::class, 'test_id')->orderBy('position');
	}

	/**
	 * Historique des statuts, du plus récent au plus ancien ; l'ULID, trié par
	 * date, départage deux changements de la même seconde.
	 *
	 * @return HasMany<TestStatusChange, $this>
	 */
	public function statusChanges(): HasMany
	{
		return $this->hasMany(TestStatusChange::class, 'test_id')->latest()->orderByDesc('id');
	}

	/**
	 * Vulnérabilités du test (vulnerabilites-3).
	 *
	 * @return HasMany<Vulnerability, $this>
	 */
	public function vulnerabilities(): HasMany
	{
		return $this->hasMany(Vulnerability::class, 'test_id');
	}

	/**
	 * Équipe du test (engagement-9) : chefs de projet et testeurs affectés.
	 *
	 * @return HasMany<TestMember, $this>
	 */
	public function members(): HasMany
	{
		return $this->hasMany(TestMember::class, 'test_id');
	}

	/**
	 * Membres de l'équipe en état de travailler : compte activé, ni désactivé ni
	 * supprimé. Eux seuls peuvent recevoir une tâche (deroulement-2).
	 *
	 * @return Collection<int, User> Comptes, dans l'ordre de leur nom.
	 */
	public function availableMembers(): Collection
	{
		return User::query()
			->whereIn('id', $this->members()->select('user_id'))
			->orderBy('name')
			->get()
			->filter(fn (User $user) => $user->canSignIn())
			->values();
	}

	/**
	 * Tâches ouvertes à réattribuer (deroulement-2, 11.06) : elles ont des
	 * assignés, mais plus aucun n'est disponible (compte désactivé ou supprimé,
	 * membre retiré de l'équipe). Calculées à la lecture : une réactivation ou
	 * une réattribution suffit à les faire disparaître de la liste.
	 *
	 * @return HasMany<Task, $this>
	 */
	public function unattendedTasks(): HasMany
	{
		$available = $this->availableMembers()->modelKeys();

		return $this->tasks()
			->whereIn('status', array_map(fn (TaskStatus $status) => $status->value, TaskStatus::open()))
			->whereHas('assignees')
			->whereDoesntHave('assignees', fn (Builder $query) => $query->whereIn('users.id', $available));
	}

	/**
	 * Objectifs du test (engagement-6), dans l'ordre de leur numéro.
	 *
	 * @return HasMany<Objective, $this>
	 */
	public function objectives(): HasMany
	{
		return $this->hasMany(Objective::class, 'test_id')->orderBy('number');
	}

	/**
	 * Tâches du test (deroulement-1, 11.08), dans l'ordre de leur numéro.
	 *
	 * @return HasMany<Task, $this>
	 */
	public function tasks(): HasMany
	{
		return $this->hasMany(Task::class, 'test_id')->orderBy('number');
	}

	/**
	 * Méthodologies déclarées par le test (engagement-6, 11.13).
	 *
	 * @return HasMany<TestMethodology, $this>
	 */
	public function methodologies(): HasMany
	{
		return $this->hasMany(TestMethodology::class, 'test_id');
	}

	/**
	 * Compte qui a créé le test.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function creator(): BelongsTo
	{
		return $this->belongsTo(User::class, 'created_by');
	}

	/**
	 * Vrai si le sous-module du périmètre est actif pour le test : le réseau
	 * l'est toujours, les applications et le cloud une fois activés (engagement-7).
	 *
	 * @param ScopeModule $module Sous-module.
	 * @return bool
	 */
	public function hasScopeModule(ScopeModule $module): bool
	{
		return $module === ScopeModule::Network || in_array($module->value, $this->scope_modules ?? [], true);
	}

	/**
	 * Ressources cloud et SaaS incluses dont l'autorisation du fournisseur ou de
	 * l'éditeur n'est pas tracée (référence et date) : alerte au passage du test
	 * « En cours » (engagement-7). Triées par libellé.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public function missingAuthorizations(): array
	{
		$missing = [];
		$resources = ScopeObject::query()
			->where('test_id', $this->id)
			->where('type', ScopeObjectType::CloudResource->value)
			->where('included', true)
			->with('cloudResource')
			->orderBy('label')
			->get();
		foreach ($resources as $resource) {
			/** @var ScopeCloudResource|null $detail */
			$detail = $resource->cloudResource;
			if ($detail === null || ! $detail->isAuthorized()) {
				$missing[] = ['id' => $resource->id, 'label' => $resource->label];
			}
		}

		return $missing;
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'type' => TestType::class,
			'exposure' => TestExposure::class,
			'status' => TestStatus::class,
			'planned_start' => 'datetime',
			'planned_end' => 'datetime',
			'done_at' => 'datetime',
			'scope_modules' => 'array',
		];
	}

	/**
	 * Type de l'entité dans l'historique des modifications (deroulement-5).
	 *
	 * @return string
	 */
	public function historyType(): string
	{
		return 'test';
	}

	/**
	 * Test auquel se rattache l'historique des modifications.
	 *
	 * @return string
	 */
	public function historyTestId(): string
	{
		return $this->id;
	}

	/**
	 * Champs non tracés par l'historique : numéros et compteurs, sans intérêt métier.
	 *
	 * @return list<string>
	 */
	protected function historyIgnored(): array
	{
		return ['last_objective_number', 'last_task_number', 'last_execution_number', 'done_at'];
	}
}
