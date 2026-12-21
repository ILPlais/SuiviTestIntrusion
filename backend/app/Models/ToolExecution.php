<?php

namespace App\Models;

use App\History\RecordsChangeHistory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Exécution d'outil (deroulement-6, 11.08 « Exécution d'outil »), table
 * `tool_executions` : une commande et sa sortie.
 *
 * La base ne garde que les métadonnées, en clair : outil et version, auteur,
 * dates, phase, langages, origine et liens. La commande et la sortie forment
 * un contenu unique, chiffré dans le navigateur pour l'équipe du test (13.01,
 * 13.05) et déposé dans la GED ; le document est lié à l'exécution
 * (`document_links`, type `tool_execution`). Le serveur ne voit jamais le
 * clair, et l'historique (deroulement-5) ne trace que les métadonnées.
 *
 * Numérotée dans son test (X-001, X-002…) à sa création par declare() ; un
 * numéro n'est jamais réattribué. Une exécution importée (origine `import`,
 * deroulement-7) garde son contenu : seuls ses métadonnées et ses liens se
 * modifient.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property int $number
 * @property string $tool_id
 * @property string|null $tool_version
 * @property string $phase_id
 * @property int|null $user_id
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon $started_at
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $ended_at
 * @property string|null $command_language
 * @property string|null $output_language
 * @property string $origin `entry` (saisie) ou `import`.
 * @property string|null $import_format
 * @property string|null $import_name
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $created_at
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['tool_id', 'tool_version', 'phase_id', 'started_at', 'ended_at', 'command_language', 'output_language'])]
class ToolExecution extends Model
{
	use BelongsToTenant;
	use HasUlids;
	use RecordsChangeHistory {
		historyText as private baseHistoryText;
	}

	/** Origines d'une exécution : saisie, ou import d'un fichier natif. */
	public const ORIGINS = ['entry', 'import'];

	/** Formats d'import admis (deroulement-7 en V1). */
	public const IMPORT_FORMATS = ['nmap_xml'];

	/** Relations liées, par clé de requête. */
	public const LINKS = ['task_ids' => 'tasks', 'vulnerability_ids' => 'vulnerabilities', 'scope_object_ids' => 'scopeObjects'];

	/**
	 * Déclare une exécution dans un test, avec le numéro qui suit le dernier
	 * attribué (`tests.last_execution_number`) et ses liens. La ligne du test
	 * est relue verrouillée, comme pour les tâches (Task::declare()).
	 *
	 * @param PenetrationTest $test Test de l'exécution.
	 * @param array<string, mixed> $data Champs validés (métadonnées et origine).
	 * @param array<string, list<string>> $links Identifiants liés, par relation (tasks, vulnerabilities, scopeObjects).
	 * @param User $author Auteur de l'exécution.
	 * @return self
	 */
	public static function declare(PenetrationTest $test, array $data, array $links, User $author): self
	{
		return DB::transaction(function () use ($test, $data, $links, $author): self {
			PenetrationTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
			/** @var int $last */
			$last = PenetrationTest::query()->whereKey($test->id)->value('last_execution_number');
			$number = $last + 1;
			// Requête de base (toBase) : le compteur ne change pas la date de modification du test.
			PenetrationTest::query()->whereKey($test->id)->toBase()->update(['last_execution_number' => $number]);

			$execution = new self($data);
			$execution->tenant_id = $test->tenant_id;
			$execution->test_id = $test->id;
			$execution->number = $number;
			$execution->user_id = $author->id;
			$execution->origin = $data['origin'] ?? 'entry';
			$execution->import_format = $data['import_format'] ?? null;
			$execution->import_name = $data['import_name'] ?? null;
			$execution->save();
			$execution->syncLinks($links);

			return $execution;
		}, 3);
	}

	/**
	 * Remplace les liens donnés ; une relation absente du tableau est
	 * inchangée. Chaque changement est inscrit à l'historique, par références.
	 *
	 * @param array<string, list<string>> $links Identifiants liés, par relation.
	 * @return void
	 */
	public function syncLinks(array $links): void
	{
		foreach (self::LINKS as $relation) {
			if (! array_key_exists($relation, $links)) {
				continue;
			}
			$before = $this->linkLabels($relation);
			$changes = $this->{$relation}()->sync($links[$relation]);
			if ($this->wasRecentlyCreated || ($changes['attached'] === [] && $changes['detached'] === [])) {
				continue;
			}
			$this->recordHistoryValue($relation, $before, $this->linkLabels($relation));
		}
	}

	/**
	 * Références des entités liées par une relation, jointes par des virgules.
	 *
	 * @param string $relation Relation : tasks, vulnerabilities ou scopeObjects.
	 * @return string|null Null sans lien.
	 */
	private function linkLabels(string $relation): ?string
	{
		$labels = match ($relation) {
			'tasks' => $this->tasks()->orderBy('number')->get(['tasks.id', 'tasks.number'])->map(fn (Task $task) => sprintf('T-%03d', $task->number)),
			'vulnerabilities' => $this->vulnerabilities()->orderBy('reference')->pluck('reference'),
			default => $this->scopeObjects()->orderBy('label')->pluck('label'),
		};

		return $labels->isEmpty() ? null : $labels->implode(', ');
	}

	/**
	 * Référence de l'exécution dans son test : X-001, X-002…
	 *
	 * @return string
	 */
	public function reference(): string
	{
		return sprintf('X-%03d', $this->number);
	}

	/**
	 * Test de l'exécution.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Outil du catalogue.
	 *
	 * @return BelongsTo<Tool, $this>
	 */
	public function tool(): BelongsTo
	{
		return $this->belongsTo(Tool::class);
	}

	/**
	 * Phase de l'exécution.
	 *
	 * @return BelongsTo<Phase, $this>
	 */
	public function phase(): BelongsTo
	{
		return $this->belongsTo(Phase::class);
	}

	/**
	 * Auteur de l'exécution.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'user_id');
	}

	/**
	 * Tâches liées.
	 *
	 * @return BelongsToMany<Task, $this>
	 */
	public function tasks(): BelongsToMany
	{
		return $this->belongsToMany(Task::class);
	}

	/**
	 * Vulnérabilités que l'exécution révèle.
	 *
	 * @return BelongsToMany<Vulnerability, $this>
	 */
	public function vulnerabilities(): BelongsToMany
	{
		return $this->belongsToMany(Vulnerability::class);
	}

	/**
	 * Objets du périmètre visés (cibles).
	 *
	 * @return BelongsToMany<ScopeObject, $this>
	 */
	public function scopeObjects(): BelongsToMany
	{
		return $this->belongsToMany(ScopeObject::class);
	}

	/**
	 * Liens vers les documents de la GED : le contenu chiffré et ses versions.
	 *
	 * @return HasMany<DocumentLink, $this>
	 */
	public function documentLinks(): HasMany
	{
		return $this->hasMany(DocumentLink::class, 'linkable_id')->where('linkable_type', 'tool_execution');
	}

	/**
	 * Type de sujet dans l'historique des modifications.
	 *
	 * @return string
	 */
	public function historyType(): string
	{
		return 'execution';
	}

	/**
	 * Test de l'exécution, pour l'historique.
	 *
	 * @return string
	 */
	public function historyTestId(): string
	{
		return $this->test_id;
	}

	/**
	 * Champs jamais tracés : le numéro ne change pas, l'origine non plus.
	 *
	 * @return list<string>
	 */
	protected function historyIgnored(): array
	{
		return ['number', 'origin', 'import_format', 'import_name', 'user_id'];
	}

	/**
	 * Valeur lisible d'un champ : l'outil par son nom, le reste comme pour
	 * tout sujet de l'historique.
	 *
	 * @param string $field Nom du champ.
	 * @param mixed $raw Valeur brute, telle qu'en base.
	 * @return string|null
	 */
	protected function historyText(string $field, mixed $raw): ?string
	{
		if ($field === 'tool_id' && $raw !== null) {
			return (string) (Tool::query()->whereKey($raw)->value('name') ?? $raw);
		}

		return $this->baseHistoryText($field, $raw);
	}

	/**
	 * Conversions des attributs.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'number' => 'integer',
			'started_at' => 'datetime',
			'ended_at' => 'datetime',
		];
	}
}
