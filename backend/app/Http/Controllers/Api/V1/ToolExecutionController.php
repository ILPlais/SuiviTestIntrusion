<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ScopeObjectType;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\ScopeObject;
use App\Models\Task;
use App\Models\TeamComment;
use App\Models\Tool;
use App\Models\ToolExecution;
use App\Models\User;
use App\Models\Vulnerability;
use App\Policies\DocumentPolicy;
use App\Policies\PenetrationTestPolicy;
use App\Policies\ScopeObjectPolicy;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Catalogue d'outils et exécutions d'outils (deroulement-6, 11.08 « Outils »).
 *
 * - `/tests/{test}/tools` : catalogue de l'organisation du test, avec la
 *   dernière version saisie pour chaque outil dans ce test (pré-remplissage) ;
 *   tout membre de l'équipe le complète.
 * - `/tests/{test}/executions`, `/executions/{execution}` : métadonnées en
 *   clair des exécutions. Le contenu (commande et sortie) est un document de la
 *   GED, chiffré dans le navigateur et lié à l'exécution (type
 *   `tool_execution`) : ce contrôleur ne le voit jamais, il indique seulement
 *   le document courant et si l'utilisateur détient sa clé. La recherche porte
 *   sur les métadonnées seules.
 *
 * Ce sont des pièces de travail de l'équipe : seuls les testeurs et le chef de
 * projet de l'organisation, et l'administrateur d'instance, les lisent
 * (ScopeObjectPolicy::manages()) ; le client final n'y a pas accès (403), et
 * ne figure pas au trousseau du contenu (13.05). Déclarer une exécution
 * demande d'être membre de l'équipe du test, comme déposer son contenu dans la
 * GED ; la modifier ou la supprimer revient à son auteur ou au chef de projet.
 */
class ToolExecutionController extends Controller
{
	/** Nombre maximal d'exécutions renvoyées par une liste. */
	private const LIST_LIMIT = 500;

	/**
	 * Catalogue d'outils de l'organisation du test.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function tools(Request $request, PenetrationTest $test): JsonResponse
	{
		$this->authorizeTeam($this->user($request), $test);
		$tools = Tool::query()->where('tenant_id', $test->tenant_id)->orderBy('name')->get();
		// Dernière version saisie de chaque outil dans ce test (11.08).
		$versions = ToolExecution::query()
			->where('test_id', $test->id)
			->whereNotNull('tool_version')
			->orderBy('number')
			->pluck('tool_version', 'tool_id');

		return new JsonResponse([
			'data' => $tools->map(fn (Tool $tool) => $this->presentTool($tool) + ['last_version' => $versions[$tool->id] ?? null])->all(),
			'meta' => [
				'languages' => Tool::LANGUAGES,
				'display_limit' => (int) config('suivi.executions.display_limit'),
				'import_max_size' => (int) config('suivi.executions.import_max_size'),
			],
		]);
	}

	/**
	 * Ajoute un outil au catalogue de l'organisation du test.
	 *
	 * @param Request $request Requête portant le nom, le lien et les langages.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function storeTool(Request $request, PenetrationTest $test): JsonResponse
	{
		$user = $this->user($request);
		$this->authorizeTeam($user, $test);
		$valid = $request->validate([
			'name' => ['required', 'string', 'max:100', Rule::unique('tools', 'name')->where('tenant_id', $test->tenant_id)],
			'url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
			'command_language' => ['sometimes', 'nullable', Rule::in(Tool::LANGUAGES)],
			'output_language' => ['sometimes', 'nullable', Rule::in(Tool::LANGUAGES)],
		]);
		$tool = new Tool($valid);
		$tool->name = trim($tool->name);
		$tool->tenant_id = $test->tenant_id;
		$tool->created_by = $user->id;
		$tool->save();

		return new JsonResponse(['data' => $this->presentTool($tool) + ['last_version' => null]], 201);
	}

	/**
	 * Exécutions du test, de la plus récente à la plus ancienne, filtrables par
	 * tâche, vulnérabilité, objet du périmètre, phase ou outil ; `search` porte
	 * sur les métadonnées en clair (outil, version, nom du fichier importé).
	 *
	 * @param Request $request Requête de liste.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		$user = $this->user($request);
		$this->authorizeTeam($user, $test);
		$valid = $request->validate([
			'filter' => ['sometimes', 'array'],
			'filter.task_id' => ['sometimes', 'string', 'size:26'],
			'filter.vulnerability_id' => ['sometimes', 'string', 'size:26'],
			'filter.scope_object_id' => ['sometimes', 'string', 'size:26'],
			'filter.phase_id' => ['sometimes', 'string', 'size:26'],
			'filter.tool_id' => ['sometimes', 'string', 'size:26'],
			'search' => ['sometimes', 'nullable', 'string', 'max:100'],
		]);
		$filter = $valid['filter'] ?? [];
		$search = trim((string) ($valid['search'] ?? ''));

		$executions = ToolExecution::query()
			->where('test_id', $test->id)
			->when(isset($filter['task_id']), fn (Builder $query) => $query->whereHas('tasks', fn (Builder $tasks) => $tasks->whereKey($filter['task_id'])))
			->when(isset($filter['vulnerability_id']), fn (Builder $query) => $query->whereHas('vulnerabilities', fn (Builder $vulnerabilities) => $vulnerabilities->whereKey($filter['vulnerability_id'])))
			->when(isset($filter['scope_object_id']), fn (Builder $query) => $query->whereHas('scopeObjects', fn (Builder $objects) => $objects->whereKey($filter['scope_object_id'])))
			->when(isset($filter['phase_id']), fn (Builder $query) => $query->where('phase_id', $filter['phase_id']))
			->when(isset($filter['tool_id']), fn (Builder $query) => $query->where('tool_id', $filter['tool_id']))
			->when($search !== '', fn (Builder $query) => $query->where(function (Builder $where) use ($search): void {
				// Jokers saisis neutralisés : `!` échappe `%`, `_` et lui-même sur tous les SGBD.
				$like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
				$where->whereRaw("LOWER(tool_version) LIKE ? ESCAPE '!'", [$like])
					->orWhereRaw("LOWER(import_name) LIKE ? ESCAPE '!'", [$like])
					->orWhereHas('tool', fn (Builder $tool) => $tool->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]));
			}))
			->with($this->relations())
			->orderByDesc('number')
			->limit(self::LIST_LIMIT)
			->get();
		$contents = $this->contents($executions, $user);

		return new JsonResponse([
			'data' => $executions->map(fn (ToolExecution $execution) => $this->present($execution, $user, $contents))->all(),
			'meta' => ['display_limit' => (int) config('suivi.executions.display_limit')],
		]);
	}

	/**
	 * Une exécution.
	 *
	 * @param Request $request Requête courante.
	 * @param ToolExecution $execution Exécution résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function show(Request $request, ToolExecution $execution): JsonResponse
	{
		$user = $this->user($request);
		$this->authorizeTeam($user, $this->testOf($execution));

		return new JsonResponse(['data' => $this->detail($execution, $user)]);
	}

	/**
	 * Déclare une exécution (membre de l'équipe du test). Le navigateur dépose
	 * ensuite son contenu chiffré dans la GED, lié à l'exécution.
	 *
	 * @param Request $request Requête portant les métadonnées et les liens.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, PenetrationTest $test): JsonResponse
	{
		$user = $this->user($request);
		$this->authorizeTeam($user, $test);
		abort_unless(DocumentPolicy::isTeamMember($user, $test), 403);
		$valid = $request->validate([
			...$this->rules($test, 'required'),
			'origin' => ['sometimes', Rule::in(ToolExecution::ORIGINS)],
			'import_format' => ['required_if:origin,import', 'nullable', Rule::in(ToolExecution::IMPORT_FORMATS)],
			'import_name' => ['required_if:origin,import', 'nullable', 'string', 'max:255'],
		]);
		$data = $this->normalizeDates($valid);
		if (($data['origin'] ?? 'entry') !== 'import') {
			$data['import_format'] = $data['import_name'] = null;
		}
		$execution = ToolExecution::declare($test, $data, $this->links($valid), $user);

		return new JsonResponse(['data' => $this->detail($execution, $user)], 201);
	}

	/**
	 * Modifie les métadonnées et les liens d'une exécution (son auteur, ou le
	 * chef de projet). Le contenu se remplace par une nouvelle version de son
	 * document dans la GED, sauf pour une exécution importée.
	 *
	 * @param Request $request Requête portant les champs modifiés.
	 * @param ToolExecution $execution Exécution résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function update(Request $request, ToolExecution $execution): JsonResponse
	{
		$user = $this->user($request);
		$test = $this->testOf($execution);
		$this->authorizeTeam($user, $test);
		abort_unless($this->canEdit($execution, $user), 403);
		$valid = $request->validate($this->rules($test, 'sometimes'));
		$data = $this->normalizeDates($valid, $execution->started_at, $execution->ended_at);

		DB::transaction(function () use ($execution, $data, $valid): void {
			$execution->fill(array_intersect_key($data, array_flip(['tool_id', 'tool_version', 'phase_id', 'started_at', 'ended_at', 'command_language', 'output_language'])));
			$execution->save();
			$execution->syncLinks($this->links($valid));
		});

		return new JsonResponse(['data' => $this->detail($execution->refresh(), $user)]);
	}

	/**
	 * Supprime une exécution (son auteur, ou le chef de projet). Le document
	 * qui porte son contenu reste dans la GED, rattaché au test : ses règles
	 * de rétention et de purge s'appliquent (11.11).
	 *
	 * @param Request $request Requête courante.
	 * @param ToolExecution $execution Exécution résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroy(Request $request, ToolExecution $execution): JsonResponse
	{
		$user = $this->user($request);
		$this->authorizeTeam($user, $this->testOf($execution));
		abort_unless($this->canEdit($execution, $user), 403);

		DB::transaction(function () use ($execution): void {
			foreach ($execution->documentLinks()->get() as $link) {
				$linked = DocumentLink::query()
					->where('document_id', $link->document_id)
					->where('linkable_type', 'test')
					->where('linkable_id', $execution->test_id)
					->exists();
				$linked ? $link->delete() : $link->update(['linkable_type' => 'test', 'linkable_id' => $execution->test_id]);
			}
			$execution->delete();
		});

		return new JsonResponse(null, 204);
	}

	/**
	 * Signale au chef de projet qu'un balayage importé a touché des machines
	 * exclues du périmètre (deroulement-7, 11.08 « Nmap XML ») : le navigateur,
	 * qui seul lit le fichier, envoie les machines exclues rapprochées. Le
	 * signal est un commentaire du fil du test qui mentionne les chefs de
	 * projet disponibles de l'équipe (les notifications viendront avec
	 * exploitation-1), et une entrée du journal d'audit. Seules des métadonnées
	 * déjà en clair (adresses du périmètre) y figurent, jamais le contenu.
	 *
	 * @param Request $request Requête portant les machines exclues touchées.
	 * @param ToolExecution $execution Exécution importée (404 sinon).
	 * @return JsonResponse
	 */
	public function reportExcluded(Request $request, ToolExecution $execution): JsonResponse
	{
		$user = $this->user($request);
		$test = $this->testOf($execution);
		$this->authorizeTeam($user, $test);
		abort_unless($this->canEdit($execution, $user), 403);
		abort_if($execution->origin !== 'import', 409);
		// Un seul signalement par import : un nouvel appel ne relance pas les chefs de projet.
		abort_if(AuditEvent::query()->where('action', AuditAction::ExcludedTargetScanned->value)->where('subject_id', $execution->id)->exists(), 409);
		$valid = $request->validate([
			'scope_object_ids' => ['required', 'array', 'min:1', 'max:500'],
			'scope_object_ids.*' => ['string', 'distinct', 'size:26'],
		]);
		$hosts = ScopeObject::query()
			->whereKey($valid['scope_object_ids'])
			->where('test_id', $test->id)
			->where('type', ScopeObjectType::Host->value)
			->where('included', false)
			// Seules les cibles de l'exécution peuvent être signalées en son nom.
			->whereIn('id', $execution->scopeObjects()->select('scope_objects.id'))
			->orderBy('label')
			->get();
		if ($hosts->count() !== count($valid['scope_object_ids'])) {
			throw ValidationException::withMessages(['scope_object_ids' => [__('validation.custom.excluded_targets.not_excluded')]]);
		}
		$labels = $hosts->pluck('label')->implode(', ');
		$managers = $test->availableMembers()->filter(fn (User $member) => PenetrationTestPolicy::manages($member, $member->roleIn($test->tenant_id)))->modelKeys();

		DB::transaction(function () use ($execution, $test, $user, $labels, $managers, $hosts): void {
			// Borné à la longueur d'un commentaire : la liste des machines peut être longue.
			$comment = new TeamComment(['body' => mb_substr(__('executions.excluded_targets', ['reference' => $execution->reference(), 'tool' => $execution->tool?->name, 'targets' => $labels]), 0, 4000)]);
			$comment->tenant_id = $test->tenant_id;
			$comment->test_id = $test->id;
			$comment->user_id = $user->id;
			$comment->save();
			$comment->mentions()->attach($managers);
			app(AuditLog::class)->record(AuditAction::ExcludedTargetScanned, $execution, after: [
				'reference' => $execution->reference(),
				'scope_object_ids' => $hosts->modelKeys(),
			]);
		});

		return new JsonResponse(['data' => ['targets' => $hosts->count(), 'notified' => count($managers)]], 201);
	}

	/**
	 * Règles de validation des métadonnées et des liens.
	 *
	 * @param PenetrationTest $test Test de l'exécution.
	 * @param string $presence `required` à la déclaration, `sometimes` à la modification.
	 * @return array<string, list<mixed>>
	 */
	private function rules(PenetrationTest $test, string $presence): array
	{
		return [
			'tool_id' => [$presence, 'required', 'string', 'size:26', $this->toolOf($test)],
			'tool_version' => ['sometimes', 'nullable', 'string', 'max:100'],
			'phase_id' => [$presence, 'required', 'string', 'size:26', $this->ofTest(Phase::class, $test, 'phase')],
			'started_at' => [$presence, 'required', 'date'],
			'ended_at' => ['sometimes', 'nullable', 'date'],
			'command_language' => ['sometimes', 'nullable', Rule::in(Tool::LANGUAGES)],
			'output_language' => ['sometimes', 'nullable', Rule::in(Tool::LANGUAGES)],
			'task_ids' => ['sometimes', 'array', 'max:100', $this->ofTest(Task::class, $test, 'task')],
			'task_ids.*' => ['string', 'distinct', 'size:26'],
			'vulnerability_ids' => ['sometimes', 'array', 'max:200', $this->ofTest(Vulnerability::class, $test, 'vulnerability')],
			'vulnerability_ids.*' => ['string', 'distinct', 'size:26'],
			'scope_object_ids' => ['sometimes', 'array', 'max:500', $this->ofTest(ScopeObject::class, $test, 'scope_object')],
			'scope_object_ids.*' => ['string', 'distinct', 'size:26'],
		];
	}

	/**
	 * Ramène les dates reçues en UTC et vérifie que la fin ne précède pas le
	 * début. Plage bornée, comme pour les dates prévues : une année extrême
	 * serait refusée par certains SGBD.
	 *
	 * @param array<string, mixed> $valid Données validées.
	 * @param CarbonInterface|null $currentStart Début actuel, pour une modification.
	 * @param CarbonInterface|null $currentEnd Fin actuelle, pour une modification.
	 * @return array<string, mixed>
	 *
	 * @throws ValidationException Date hors plage, ou fin avant le début.
	 */
	private function normalizeDates(array $valid, ?CarbonInterface $currentStart = null, ?CarbonInterface $currentEnd = null): array
	{
		foreach (['started_at', 'ended_at'] as $field) {
			if (isset($valid[$field])) {
				$date = Date::parse($valid[$field])->utc();
				if ($date->year < 2000 || $date->year > 2099) {
					throw ValidationException::withMessages([$field => [__('validation.custom.planned.range')]]);
				}
				$valid[$field] = $date;
			}
		}
		$start = $valid['started_at'] ?? $currentStart;
		$end = array_key_exists('ended_at', $valid) ? $valid['ended_at'] : $currentEnd;
		if ($start instanceof CarbonInterface && $end instanceof CarbonInterface && $end->lt($start)) {
			throw ValidationException::withMessages(['ended_at' => [__('validation.custom.ended_at.before_start')]]);
		}

		return $valid;
	}

	/**
	 * Liens envoyés, par relation de l'exécution ; une liste absente est inchangée.
	 *
	 * @param array<string, mixed> $valid Données validées.
	 * @return array<string, list<string>>
	 */
	private function links(array $valid): array
	{
		$links = [];
		foreach (ToolExecution::LINKS as $field => $relation) {
			if (array_key_exists($field, $valid)) {
				$links[$relation] = array_values(array_unique($valid[$field]));
			}
		}

		return $links;
	}

	/**
	 * Règle : l'outil appartient au catalogue de l'organisation du test (un
	 * administrateur d'instance voit plusieurs catalogues).
	 *
	 * @param PenetrationTest $test Test de l'exécution.
	 * @return Closure(string, mixed, Closure): void
	 */
	private function toolOf(PenetrationTest $test): Closure
	{
		return function (string $attribute, mixed $value, Closure $fail) use ($test): void {
			if (! is_string($value) || ! Tool::query()->whereKey($value)->where('tenant_id', $test->tenant_id)->exists()) {
				$fail(__('validation.custom.tool_id.of_tenant'));
			}
		};
	}

	/**
	 * Règle : l'identifiant, ou chaque identifiant de la liste, désigne une
	 * entité du test (lue à travers le filtre d'organisation).
	 *
	 * @param class-string<Model> $model Modèle lié.
	 * @param PenetrationTest $test Test de l'exécution.
	 * @param string $kind Clé du message (`phase`, `task`, `vulnerability`, `scope_object`).
	 * @return Closure(string, mixed, Closure): void
	 */
	private function ofTest(string $model, PenetrationTest $test, string $kind): Closure
	{
		return function (string $attribute, mixed $value, Closure $fail) use ($model, $test, $kind): void {
			$list = is_array($value) ? $value : [$value];
			$ids = array_values(array_unique(array_filter($list, 'is_string')));
			if (count($ids) !== count($list) || $model::query()->whereKey($ids)->where('test_id', $test->id)->count() !== count($ids)) {
				$fail(__("validation.custom.execution_links.{$kind}"));
			}
		};
	}

	/**
	 * Refuse (403) un utilisateur hors de l'équipe de l'organisation du test.
	 *
	 * @param User $user Utilisateur courant.
	 * @param PenetrationTest $test Test visé.
	 * @return void
	 */
	private function authorizeTeam(User $user, PenetrationTest $test): void
	{
		abort_unless(ScopeObjectPolicy::manages($user, $user->roleIn($test->tenant_id)), 403);
	}

	/**
	 * Vrai si l'utilisateur peut modifier ou supprimer l'exécution : son
	 * auteur, ou le chef de projet (ou l'administrateur d'instance).
	 *
	 * @param ToolExecution $execution Exécution visée.
	 * @param User $user Utilisateur courant.
	 * @return bool
	 */
	private function canEdit(ToolExecution $execution, User $user): bool
	{
		return $execution->user_id === $user->id || PenetrationTestPolicy::manages($user, $user->roleIn($execution->tenant_id));
	}

	/**
	 * Relations présentées avec une exécution.
	 *
	 * @return list<string>
	 */
	private function relations(): array
	{
		return ['tool', 'author:id,name', 'tasks:id,number,title', 'vulnerabilities:id,reference,title', 'scopeObjects:id,type,label'];
	}

	/**
	 * Document courant de chaque exécution (dernière version prête), avec
	 * l'indication d'une clé pour l'utilisateur.
	 *
	 * @param Collection<int, ToolExecution> $executions Exécutions présentées.
	 * @param User $user Utilisateur courant.
	 * @return array<string, Document> Document par identifiant d'exécution.
	 */
	private function contents(Collection $executions, User $user): array
	{
		if ($executions->isEmpty()) {
			return [];
		}
		$links = DocumentLink::query()
			->where('linkable_type', 'tool_execution')
			->whereIn('linkable_id', $executions->modelKeys())
			->get(['document_id', 'linkable_id']);
		$documents = Document::query()
			->whereIn('id', $links->pluck('document_id'))
			->where('status', DocumentStatus::Ready)
			->whereNull('superseded_at')
			->withExists(['keyring as has_key' => fn ($query) => $query->where('user_id', $user->id)])
			->get()
			->keyBy('id');
		$contents = [];
		foreach ($links as $link) {
			$document = $documents[$link->document_id] ?? null;
			if ($document instanceof Document) {
				$contents[$link->linkable_id] = $document;
			}
		}

		return $contents;
	}

	/**
	 * Représentation complète d'une exécution.
	 *
	 * @param ToolExecution $execution Exécution à présenter.
	 * @param User $user Utilisateur courant.
	 * @return array<string, mixed>
	 */
	private function detail(ToolExecution $execution, User $user): array
	{
		$execution->load($this->relations());

		return $this->present($execution, $user, $this->contents(new Collection([$execution]), $user));
	}

	/**
	 * Représentation d'une exécution : métadonnées, liens et document du
	 * contenu (jamais le contenu lui-même).
	 *
	 * @param ToolExecution $execution Exécution, relations chargées.
	 * @param User $user Utilisateur courant.
	 * @param array<string, Document> $contents Document courant par exécution.
	 * @return array<string, mixed>
	 */
	private function present(ToolExecution $execution, User $user, array $contents): array
	{
		$document = $contents[$execution->id] ?? null;
		/** @var Tool $tool */
		$tool = $execution->tool;

		return [
			'id' => $execution->id,
			'reference' => $execution->reference(),
			'number' => $execution->number,
			'tool' => $this->presentTool($tool),
			'tool_version' => $execution->tool_version,
			'phase_id' => $execution->phase_id,
			'author' => $execution->author?->name,
			'started_at' => $execution->started_at->toIso8601ZuluString(),
			'ended_at' => $execution->ended_at?->toIso8601ZuluString(),
			'command_language' => $execution->command_language,
			'output_language' => $execution->output_language,
			'origin' => $execution->origin,
			'import_format' => $execution->import_format,
			'import_name' => $execution->import_name,
			'tasks' => $execution->tasks->map(fn (Task $task) => ['id' => $task->id, 'reference' => sprintf('T-%03d', $task->number), 'title' => $task->title])->all(),
			'vulnerabilities' => $execution->vulnerabilities->map(fn (Vulnerability $vulnerability) => ['id' => $vulnerability->id, 'reference' => $vulnerability->reference, 'title' => $vulnerability->title])->all(),
			'scope_objects' => $execution->scopeObjects->map(fn (ScopeObject $object) => ['id' => $object->id, 'type' => $object->type, 'label' => $object->label])->all(),
			'content' => $document === null ? null : [
				'document_id' => $document->id,
				'plain_size' => $document->plain_size,
				'has_key' => (bool) $document->getAttribute('has_key'),
			],
			'can_edit' => $this->canEdit($execution, $user),
			'created_at' => $execution->created_at?->toIso8601ZuluString(),
		];
	}

	/**
	 * Représentation d'un outil du catalogue.
	 *
	 * @param Tool $tool Outil.
	 * @return array<string, mixed>
	 */
	private function presentTool(Tool $tool): array
	{
		return [
			'id' => $tool->id,
			'name' => $tool->name,
			'url' => $tool->url,
			'command_language' => $tool->command_language,
			'output_language' => $tool->output_language,
		];
	}

	/**
	 * Test d'une exécution.
	 *
	 * @param ToolExecution $execution Exécution.
	 * @return PenetrationTest
	 */
	private function testOf(ToolExecution $execution): PenetrationTest
	{
		/** @var PenetrationTest */
		return $execution->test()->firstOrFail();
	}

	/**
	 * Utilisateur authentifié de la requête.
	 *
	 * @param Request $request Requête courante.
	 * @return User
	 */
	private function user(Request $request): User
	{
		/** @var User */
		return $request->user();
	}
}
