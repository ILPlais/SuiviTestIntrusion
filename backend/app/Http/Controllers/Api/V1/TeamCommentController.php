<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PenetrationTest;
use App\Models\Remediation;
use App\Models\Task;
use App\Models\TeamComment;
use App\Models\User;
use App\Models\Vulnerability;
use App\Policies\PenetrationTestPolicy;
use App\Policies\ScopeObjectPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Commentaires d'équipe et mentions (deroulement-4, 11.08 « Collaboration »).
 *
 * Un fil par sujet : le test (`/tests/{test}/comments`), une tâche
 * (`/tasks/{task}/comments`), une vulnérabilité
 * (`/vulnerabilities/{vulnerability}/comments`) ou sa mesure
 * (`/vulnerabilities/{vulnerability}/remediation/comments`). Le filtre global
 * rend un sujet d'une organisation étrangère introuvable (404).
 *
 * Ce sont des échanges internes à l'équipe : seuls les testeurs et le chef de
 * projet de l'organisation, et l'administrateur d'instance
 * (ScopeObjectPolicy::manages()), les lisent et en écrivent ; le client final
 * n'y a pas accès (403), bien qu'il voie les fiches commentées. Une mention
 * désigne un membre disponible de l'équipe du test ; les notifications qui en
 * découlent viendront avec exploitation-1. Un commentaire se retire par son
 * auteur ou par le chef de projet ; il ne se modifie pas.
 */
class TeamCommentController extends Controller
{
	/** Longueur maximale d'un commentaire, en caractères. */
	private const MAX_LENGTH = 4000;

	/**
	 * Fil du test lui-même.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function testIndex(Request $request, PenetrationTest $test): JsonResponse
	{
		return $this->thread($request, $test, []);
	}

	/**
	 * Commente le test lui-même.
	 *
	 * @param Request $request Requête portant le texte et les mentions.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function testStore(Request $request, PenetrationTest $test): JsonResponse
	{
		return $this->post($request, $test, []);
	}

	/**
	 * Fil d'une tâche.
	 *
	 * @param Request $request Requête courante.
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function taskIndex(Request $request, Task $task): JsonResponse
	{
		return $this->thread($request, $task->test()->firstOrFail(), ['task_id' => $task->id]);
	}

	/**
	 * Commente une tâche.
	 *
	 * @param Request $request Requête portant le texte et les mentions.
	 * @param Task $task Tâche résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function taskStore(Request $request, Task $task): JsonResponse
	{
		return $this->post($request, $task->test()->firstOrFail(), ['task_id' => $task->id]);
	}

	/**
	 * Fil d'une vulnérabilité (sans celui de sa mesure).
	 *
	 * @param Request $request Requête courante.
	 * @param Vulnerability $vulnerability Vulnérabilité résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function vulnerabilityIndex(Request $request, Vulnerability $vulnerability): JsonResponse
	{
		return $this->thread($request, $vulnerability->test()->firstOrFail(), ['vulnerability_id' => $vulnerability->id]);
	}

	/**
	 * Commente une vulnérabilité.
	 *
	 * @param Request $request Requête portant le texte et les mentions.
	 * @param Vulnerability $vulnerability Vulnérabilité résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function vulnerabilityStore(Request $request, Vulnerability $vulnerability): JsonResponse
	{
		return $this->post($request, $vulnerability->test()->firstOrFail(), ['vulnerability_id' => $vulnerability->id]);
	}

	/**
	 * Fil de la mesure (fiche de remédiation) d'une vulnérabilité.
	 *
	 * @param Request $request Requête courante.
	 * @param Vulnerability $vulnerability Vulnérabilité résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function remediationIndex(Request $request, Vulnerability $vulnerability): JsonResponse
	{
		return $this->thread($request, $vulnerability->test()->firstOrFail(), $this->remediationSubject($vulnerability));
	}

	/**
	 * Commente la mesure d'une vulnérabilité.
	 *
	 * @param Request $request Requête portant le texte et les mentions.
	 * @param Vulnerability $vulnerability Vulnérabilité résolue à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function remediationStore(Request $request, Vulnerability $vulnerability): JsonResponse
	{
		return $this->post($request, $vulnerability->test()->firstOrFail(), $this->remediationSubject($vulnerability));
	}

	/**
	 * Retire un commentaire : son auteur, ou le chef de projet.
	 *
	 * @param Request $request Requête courante.
	 * @param TeamComment $teamComment Commentaire résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroy(Request $request, TeamComment $teamComment): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();
		$this->authorizeTeam($user, $teamComment->tenant_id);
		abort_unless($this->canDelete($teamComment, $user), 403);
		$teamComment->delete();

		return new JsonResponse(null, 204);
	}

	/**
	 * Présente un fil, du plus ancien au plus récent, avec les membres que
	 * l'utilisateur peut mentionner.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test du sujet.
	 * @param array<string, string> $subject Liens du sujet (vides pour le test lui-même).
	 * @return JsonResponse
	 */
	private function thread(Request $request, PenetrationTest $test, array $subject): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();
		$this->authorizeTeam($user, $test->tenant_id);

		$comments = $this->subjectQuery($test, $subject)
			->with(['author:id,name', 'mentions:id,name'])
			->oldest()->orderBy('id')
			->get();

		return new JsonResponse([
			'data' => $comments->map(fn (TeamComment $comment) => $this->present($comment, $user))->all(),
			'meta' => ['mentionable' => $this->mentionable($test)],
		]);
	}

	/**
	 * Enregistre un commentaire et ses mentions.
	 *
	 * @param Request $request Requête portant le texte et les mentions.
	 * @param PenetrationTest $test Test du sujet.
	 * @param array<string, string> $subject Liens du sujet (vides pour le test lui-même).
	 * @return JsonResponse
	 *
	 * @throws ValidationException Une personne mentionnée n'est pas un membre disponible de l'équipe.
	 */
	private function post(Request $request, PenetrationTest $test, array $subject): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();
		$this->authorizeTeam($user, $test->tenant_id);
		$valid = $request->validate([
			'body' => ['required', 'string', 'max:'.self::MAX_LENGTH],
			'mentions' => ['sometimes', 'array', 'max:50'],
			'mentions.*' => ['integer', 'distinct'],
		]);
		$body = trim($valid['body']);
		if ($body === '') {
			throw ValidationException::withMessages(['body' => __('validation.required', ['attribute' => __('validation.attributes.body')])]);
		}
		$mentions = array_values(array_unique(array_map('intval', $valid['mentions'] ?? [])));
		if (array_diff($mentions, $test->availableMembers()->modelKeys()) !== []) {
			throw ValidationException::withMessages(['mentions' => __('validation.custom.mentions.not_member')]);
		}

		$comment = DB::transaction(function () use ($test, $subject, $user, $body, $mentions): TeamComment {
			$comment = new TeamComment(['body' => $body]);
			$comment->tenant_id = $test->tenant_id;
			$comment->test_id = $test->id;
			foreach ($subject as $column => $id) {
				$comment->{$column} = $id;
			}
			$comment->user_id = $user->id;
			$comment->save();
			$comment->mentions()->attach($mentions);

			return $comment;
		});
		$comment->setRelation('author', $user)->load('mentions:id,name');

		return new JsonResponse(['data' => $this->present($comment, $user)], 201);
	}

	/**
	 * Commentaires d'un sujet, et d'aucun sujet plus précis : le fil du test
	 * n'inclut pas ceux de ses tâches, celui d'une vulnérabilité pas ceux de sa
	 * mesure.
	 *
	 * @param PenetrationTest $test Test du sujet.
	 * @param array<string, string> $subject Liens du sujet.
	 * @return Builder<TeamComment>
	 */
	private function subjectQuery(PenetrationTest $test, array $subject): Builder
	{
		$query = TeamComment::query()->where('test_id', $test->id);
		foreach (['task_id', 'vulnerability_id', 'remediation_id'] as $column) {
			isset($subject[$column]) ? $query->where($column, $subject[$column]) : $query->whereNull($column);
		}

		return $query;
	}

	/**
	 * Liens du sujet « mesure » : la fiche de remédiation, créée avec la
	 * vulnérabilité (vulnerabilites-5), et la vulnérabilité elle-même.
	 *
	 * @param Vulnerability $vulnerability Vulnérabilité de la mesure.
	 * @return array<string, string>
	 */
	private function remediationSubject(Vulnerability $vulnerability): array
	{
		/** @var Remediation $remediation */
		$remediation = $vulnerability->remediation()->firstOrFail();

		return ['vulnerability_id' => $vulnerability->id, 'remediation_id' => $remediation->id];
	}

	/**
	 * Refuse (403) un utilisateur hors de l'équipe de l'organisation : client
	 * final, ou compte sans rôle.
	 *
	 * @param User $user Utilisateur courant.
	 * @param string $tenantId Organisation du test.
	 * @return void
	 */
	private function authorizeTeam(User $user, string $tenantId): void
	{
		abort_unless(ScopeObjectPolicy::manages($user, $user->roleIn($tenantId)), 403);
	}

	/**
	 * Vrai si l'utilisateur peut retirer le commentaire : son auteur, ou le
	 * chef de projet de l'organisation (ou l'administrateur d'instance).
	 *
	 * @param TeamComment $comment Commentaire visé.
	 * @param User $user Utilisateur courant.
	 * @return bool
	 */
	private function canDelete(TeamComment $comment, User $user): bool
	{
		return $comment->user_id === $user->id || PenetrationTestPolicy::manages($user, $user->roleIn($comment->tenant_id));
	}

	/**
	 * Membres disponibles de l'équipe du test, que l'on peut mentionner.
	 *
	 * @param PenetrationTest $test Test du fil.
	 * @return list<array{id: int, name: string}>
	 */
	private function mentionable(PenetrationTest $test): array
	{
		return $test->availableMembers()->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name])->values()->all();
	}

	/**
	 * Représentation d'un commentaire.
	 *
	 * @param TeamComment $comment Commentaire, auteur et mentions chargés.
	 * @param User $user Utilisateur courant.
	 * @return array<string, mixed>
	 */
	private function present(TeamComment $comment, User $user): array
	{
		return [
			'id' => $comment->id,
			'body' => $comment->body,
			'author' => $comment->author?->name,
			'mentions' => $comment->mentions->map(fn (User $mentioned) => ['id' => $mentioned->id, 'name' => $mentioned->name])->all(),
			'created_at' => $comment->created_at?->toIso8601ZuluString(),
			'can_delete' => $this->canDelete($comment, $user),
		];
	}
}
