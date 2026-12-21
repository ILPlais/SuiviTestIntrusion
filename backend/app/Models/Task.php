<?php

namespace App\Models;

use App\Enums\TaskResult;
use App\Enums\TaskStatus;
use App\History\RecordsChangeHistory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tâche d'un test (deroulement-1, 11.08 « Tâches »), table `tasks` : unité de
 * travail d'une phase.
 *
 * Numérotée dans son test (T-001, T-002…) à sa création par declare() ; un
 * numéro n'est jamais réattribué. Son statut ne change que par changeStatus(),
 * qui applique les transitions, motifs et résultat de 11.08 et trace chaque
 * passage dans `task_status_changes`. Les liens vers les objectifs, les objets
 * du périmètre et les vulnérabilités relient des entités du même test (contrôlé
 * par TaskController).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property string $phase_id
 * @property int $number
 * @property string $title
 * @property string|null $description
 * @property TaskStatus $status
 * @property string|null $status_reason Motif d'un blocage ou d'un abandon.
 * @property TaskResult|null $result
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $planned_start
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $planned_end
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $actual_start
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $actual_end
 * @property int|null $time_spent Effort de l'équipe, en minutes.
 * @property int|null $created_by
 * @property int $version Augmente à chaque écriture (verrou optimiste, deroulement-2).
 * @property int|null $updated_by Auteur de la dernière écriture.
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $created_at
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['phase_id', 'title', 'description', 'result', 'planned_start', 'planned_end', 'time_spent'])]
class Task extends Model
{
	use BelongsToTenant;
	use RecordsChangeHistory;
	use HasUlids;

	/**
	 * Déclare une tâche « À faire » dans un test, avec le numéro qui suit le
	 * dernier attribué (`tests.last_task_number`), ses liens et la première
	 * entrée de son historique. La ligne du test est relue verrouillée, comme
	 * pour les objectifs (Objective::declare()) ; la phase doit y être active.
	 *
	 * @param PenetrationTest $test Test de la tâche.
	 * @param array<string, mixed> $data Champs validés de la fiche.
	 * @param array<string, list<string>> $links Identifiants liés, par relation (objectives, scopeObjects, vulnerabilities).
	 * @param User $author Auteur de la tâche.
	 * @return self
	 */
	public static function declare(PenetrationTest $test, array $data, array $links, User $author): self
	{
		return DB::transaction(function () use ($test, $data, $links, $author): self {
			/** @var PenetrationTest $locked */
			$locked = PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			$number = (int) $locked->last_task_number + 1;
			// Requête de base (toBase) : le compteur ne change pas la date de modification du test.
			PenetrationTest::query()->whereKey($test->id)->toBase()->update(['last_task_number' => $number]);
			// Revérifiée sous le verrou : la phase a pu être désactivée depuis la validation.
			if (! Phase::query()->whereKey($data['phase_id'] ?? null)->where('test_id', $test->id)->where('active', true)->exists()) {
				throw ValidationException::withMessages(['phase_id' => __('validation.custom.phase_id.inactive')]);
			}

			$task = new self($data);
			$task->tenant_id = $test->tenant_id;
			$task->test_id = $test->id;
			$task->number = $number;
			$task->status = TaskStatus::Todo;
			$task->created_by = $author->id;
			$task->version = 1;
			$task->updated_by = $author->id;
			$task->save();
			$task->syncLinks($links);
			$task->assertResultHolds();
			$task->recordStatusChange(null, TaskStatus::Todo, $author, null);

			return $task;
		}, 3);
	}

	/**
	 * Remplace les liens donnés ; une relation absente du tableau est inchangée.
	 *
	 * @param array<string, list<string>> $links Identifiants liés, par relation (objectives, scopeObjects, vulnerabilities).
	 * @return void
	 */
	public function syncLinks(array $links): void
	{
		foreach (['objectives', 'scopeObjects', 'vulnerabilities'] as $relation) {
			if (array_key_exists($relation, $links)) {
				$this->{$relation}()->sync($links[$relation]);
			}
		}
	}

	/**
	 * Refuse une écriture préparée sur une version dépassée de la tâche (409,
	 * verrou optimiste de 11.08) : quelqu'un l'a modifiée depuis le chargement.
	 * Sans version, le dernier enregistrement l'emporte. À appeler sur la tâche
	 * relue verrouillée.
	 *
	 * @param int|null $version Version chargée par le client, ou null.
	 * @return void
	 */
	public function assertVersion(?int $version): void
	{
		abort_if($version !== null && $version !== $this->version, 409);
	}

	/**
	 * Marque une écriture de la tâche : version suivante et auteur. La tâche
	 * reste à enregistrer.
	 *
	 * @param User $user Auteur de l'écriture.
	 * @return void
	 */
	public function markWrittenBy(User $user): void
	{
		$this->version++;
		$this->updated_by = $user->id;
	}

	/**
	 * Fait avancer la version des tâches liées à des entités que l'on supprime
	 * (objectif, objet du périmètre, vulnérabilité) : la clé étrangère retire le
	 * lien, et une fiche ouverte avant doit recevoir un conflit (409). À appeler
	 * dans la transaction de la suppression, avant elle ; le test est verrouillé.
	 *
	 * @param string $relation Relation concernée : `objectives`, `scopeObjects` ou `vulnerabilities`.
	 * @param string $testId Test des entités.
	 * @param list<string> $ids Identifiants des entités supprimées.
	 * @param User $by Auteur de la suppression.
	 * @return void
	 */
	public static function markLinksLost(string $relation, string $testId, array $ids, User $by): void
	{
		PenetrationTest::query()->whereKey($testId)->lockForUpdate()->firstOrFail();
		self::query()
			->where('test_id', $testId)
			->whereHas($relation, fn (Builder $query) => $query->whereKey($ids))
			->increment('version', 1, ['updated_by' => $by->id]);
	}

	/**
	 * Remplace les assignés de la tâche (chef de projet, deroulement-2). Un
	 * assigné est un membre disponible de l'équipe du test ; un assigné actuel
	 * devenu indisponible peut rester dans la liste. Le test est verrouillé, puis
	 * la tâche, comme pour toute écriture des tâches.
	 *
	 * @param list<int> $userIds Comptes assignés ; une liste vide libère la tâche.
	 * @param User $by Auteur de l'attribution.
	 * @param int|null $version Version chargée par le client.
	 * @return self La tâche à jour.
	 *
	 * @throws ValidationException Un compte n'est pas un membre disponible.
	 */
	public function assign(array $userIds, User $by, ?int $version): self
	{
		return DB::transaction(function () use ($userIds, $by, $version): self {
			[$test, $task] = $this->lockForWriting();
			$task->assertVersion($version);

			$current = $task->assignees()->pluck('users.id')->all();
			if (array_diff($userIds, $current, $test->availableMembers()->modelKeys()) !== []) {
				throw ValidationException::withMessages(['user_ids' => __('validation.custom.user_ids.not_available')]);
			}
			$before = $task->assigneeNames();
			$changes = $task->assignees()->sync($userIds);
			if ($changes['attached'] !== [] || $changes['detached'] !== []) {
				$task->markWrittenBy($by);
				$task->save();
				// Les assignés ne sont pas une colonne : l'historique les reçoit à part (deroulement-5).
				$task->recordHistoryValue('assignees', $before, $task->assigneeNames());
			}

			return $task;
		}, 3);
	}

	/**
	 * Attribue la tâche libre à un membre de l'équipe qui la prend lui-même
	 * (deroulement-2). Deux testeurs qui la prennent en même temps sont
	 * départagés par le verrou : le second est refusé (409).
	 *
	 * @param User $user Membre disponible de l'équipe (TaskPolicy::claim()).
	 * @return self La tâche à jour.
	 *
	 * @throws ValidationException La tâche n'est plus ouverte.
	 */
	public function claim(User $user): self
	{
		return DB::transaction(function () use ($user): self {
			[, $task] = $this->lockForWriting();
			abort_if($task->assignees()->exists(), 409);
			if (! $task->status->isOpen()) {
				throw ValidationException::withMessages(['status' => __('validation.custom.task_status.closed')]);
			}
			$task->assignees()->attach($user->id);
			$task->markWrittenBy($user);
			$task->save();
			$task->recordHistoryValue('assignees', null, $task->assigneeNames());

			return $task;
		}, 3);
	}

	/**
	 * Noms des assignés, joints par des virgules, pour l'historique ; null si
	 * la tâche est libre.
	 *
	 * @return string|null
	 */
	public function assigneeNames(): ?string
	{
		$names = $this->assignees()->pluck('users.name')->all();

		return $names === [] ? null : implode(', ', $names);
	}

	/**
	 * Relit, verrouillés, le test puis la tâche : l'ordre que suivent toutes les
	 * écritures des tâches. À appeler dans une transaction.
	 *
	 * @return array{0: PenetrationTest, 1: self}
	 */
	public function lockForWriting(): array
	{
		/** @var PenetrationTest $test */
		$test = PenetrationTest::query()->whereKey($this->test_id)->lockForUpdate()->firstOrFail();
		/** @var self $task */
		$task = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();

		return [$test, $task];
	}

	/**
	 * Vérifie que le résultat s'accorde avec le statut et les liens (11.08) :
	 * obligatoire pour une tâche terminée ou vérifiée, absent d'une tâche
	 * abandonnée ; « Vulnérable » exige au moins une vulnérabilité liée. Appelée
	 * dans la transaction de chaque écriture, que l'exception annule.
	 *
	 * @param string $vulnerableField Champ signalé quand « Vulnérable » n'a plus de vulnérabilité liée.
	 * @return void
	 *
	 * @throws ValidationException
	 */
	public function assertResultHolds(string $vulnerableField = 'result'): void
	{
		if ($this->result === null && in_array($this->status, [TaskStatus::Done, TaskStatus::Verified], true)) {
			throw ValidationException::withMessages(['result' => __('validation.custom.task_status.result')]);
		}
		if ($this->result !== null && $this->status === TaskStatus::Abandoned) {
			throw ValidationException::withMessages(['result' => __('validation.custom.result.abandoned')]);
		}
		if ($this->result === TaskResult::Vulnerable && ! $this->vulnerabilities()->exists()) {
			throw ValidationException::withMessages([$vulnerableField => __('validation.custom.result.vulnerable')]);
		}
	}

	/**
	 * Fait passer la tâche à un autre statut (11.08) : transition autorisée,
	 * motif d'un blocage, d'un abandon ou d'une réouverture d'une tâche
	 * vérifiée, résultat pour terminer (« Vulnérable » exige une vulnérabilité
	 * liée). Fixe la date de début réelle au passage à En cours et la date de fin
	 * réelle au passage à Terminée, si elles sont vides ; un abandon efface le
	 * résultat. Le test puis la tâche sont relus verrouillés, dans l'ordre que
	 * suivent toutes les écritures des tâches : deux changements simultanés
	 * partent chacun du statut laissé par l'autre, et la fiche ou une
	 * vulnérabilité liée ne changent pas en même temps que le statut.
	 *
	 * @param TaskStatus $to Statut visé.
	 * @param string|null $reason Motif ou commentaire (obligatoire selon la transition).
	 * @param TaskResult|null $result Résultat ; à défaut, celui déjà saisi.
	 * @param User $user Auteur du changement.
	 * @param bool $canVerify Vrai si l'auteur est chef de projet du test (TaskPolicy::verify()).
	 * @param int|null $version Version chargée par le client (verrou optimiste).
	 * @return self La tâche à jour.
	 *
	 * @throws ValidationException Transition interdite, motif ou résultat manquant.
	 * @throws AuthorizationException Transition réservée au chef de projet.
	 */
	public function changeStatus(TaskStatus $to, ?string $reason, ?TaskResult $result, User $user, bool $canVerify, ?int $version = null): self
	{
		return DB::transaction(function () use ($to, $reason, $result, $user, $canVerify, $version): self {
			[, $task] = $this->lockForWriting();
			$task->assertVersion($version);
			$from = $task->status;

			if (! $from->canBecome($to)) {
				throw ValidationException::withMessages(['status' => __('validation.custom.task_status.transition')]);
			}
			if ($from->needsProjectManager($to) && ! $canVerify) {
				throw new AuthorizationException(__('validation.custom.task_status.project_manager'));
			}
			if ($from->needsReason($to) && ($reason === null || trim($reason) === '')) {
				throw ValidationException::withMessages(['reason' => __('validation.custom.task_status.reason')]);
			}

			if ($to === TaskStatus::Done) {
				$task->result = $result ?? $task->result;
				$task->actual_end ??= now();
			}
			if ($to === TaskStatus::InProgress) {
				$task->actual_start ??= now();
			}
			if ($to === TaskStatus::Abandoned) {
				// Une tâche abandonnée n'a pas été menée : elle n'a pas de résultat.
				$task->result = null;
			}

			$reason = $reason === null || trim($reason) === '' ? null : trim($reason);
			$task->status = $to;
			$task->status_reason = $to === TaskStatus::Blocked || $to === TaskStatus::Abandoned ? $reason : null;
			$task->assertResultHolds();
			$task->markWrittenBy($user);
			$task->save();
			$task->recordStatusChange($from, $to, $user, $reason);

			return $task;
		}, 3);
	}

	/**
	 * Trace un passage de statut dans l'historique de la tâche.
	 *
	 * @param TaskStatus|null $from Statut quitté ; null à la création.
	 * @param TaskStatus $to Statut atteint.
	 * @param User $user Auteur.
	 * @param string|null $comment Motif ou commentaire.
	 * @return void
	 */
	private function recordStatusChange(?TaskStatus $from, TaskStatus $to, User $user, ?string $comment): void
	{
		$change = new TaskStatusChange(['from_status' => $from, 'to_status' => $to, 'comment' => $comment]);
		$change->tenant_id = $this->tenant_id;
		$change->user_id = $user->id;
		$this->statusChanges()->save($change);
	}

	/**
	 * Référence affichée de la tâche (« T-007 »).
	 *
	 * @return string
	 */
	public function reference(): string
	{
		return 'T-'.str_pad((string) $this->number, 3, '0', STR_PAD_LEFT);
	}

	/**
	 * Test de la tâche.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Phase de la tâche.
	 *
	 * @return BelongsTo<Phase, $this>
	 */
	public function phase(): BelongsTo
	{
		return $this->belongsTo(Phase::class);
	}

	/**
	 * Auteur de la dernière écriture (avertissement du verrou optimiste).
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function editor(): BelongsTo
	{
		return $this->belongsTo(User::class, 'updated_by');
	}

	/**
	 * Assignés : membres de l'équipe chargés de la tâche ; aucun pour une tâche libre.
	 *
	 * @return BelongsToMany<User, $this>
	 */
	public function assignees(): BelongsToMany
	{
		return $this->belongsToMany(User::class)->orderBy('users.name');
	}

	/**
	 * Objectifs couverts par la tâche.
	 *
	 * @return BelongsToMany<Objective, $this>
	 */
	public function objectives(): BelongsToMany
	{
		return $this->belongsToMany(Objective::class)->orderBy('objectives.number');
	}

	/**
	 * Objets du périmètre ciblés par la tâche.
	 *
	 * @return BelongsToMany<ScopeObject, $this>
	 */
	public function scopeObjects(): BelongsToMany
	{
		return $this->belongsToMany(ScopeObject::class)->orderBy('scope_objects.label');
	}

	/**
	 * Vulnérabilités révélées par la tâche.
	 *
	 * @return BelongsToMany<Vulnerability, $this>
	 */
	public function vulnerabilities(): BelongsToMany
	{
		return $this->belongsToMany(Vulnerability::class)->orderBy('vulnerabilities.created_at');
	}

	/**
	 * Historique des statuts, du plus récent au plus ancien.
	 *
	 * @return HasMany<TaskStatusChange, $this>
	 */
	public function statusChanges(): HasMany
	{
		return $this->hasMany(TaskStatusChange::class)->latest()->orderByDesc('id');
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'number' => 'integer',
			'status' => TaskStatus::class,
			'result' => TaskResult::class,
			'planned_start' => 'datetime',
			'planned_end' => 'datetime',
			'actual_start' => 'datetime',
			'actual_end' => 'datetime',
			'time_spent' => 'integer',
		];
	}

	/**
	 * Type de l'entité dans l'historique des modifications (deroulement-5).
	 *
	 * @return string
	 */
	public function historyType(): string
	{
		return 'task';
	}

	/**
	 * Test auquel se rattache l'historique des modifications.
	 *
	 * @return string
	 */
	public function historyTestId(): string
	{
		return $this->test_id;
	}

	/**
	 * Champs non tracés par l'historique : numéros et compteurs, sans intérêt métier.
	 *
	 * @return list<string>
	 */
	protected function historyIgnored(): array
	{
		return ['number'];
	}
}
