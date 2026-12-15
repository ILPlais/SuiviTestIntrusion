<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentComment;
use App\Models\DocumentKeyword;
use App\Models\PenetrationTest;
use App\Models\User;
use App\Policies\PenetrationTestPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Commentaires et mots-clés des documents de la GED (ged-chiffree-8, 11.11).
 *
 * Décision du 2026-12-15 : ils sont stockés en clair, comme le nom et le type,
 * et cherchés côté serveur ; l'interface avertit de n'y écrire aucun secret.
 * Ils portent sur la première version et valent donc pour toutes. Tout
 * intervenant qui voit le document (équipe, direction du test, ACL) les lit
 * et les complète ; un commentaire se retire par son auteur ou la direction.
 */
class DocumentMetadataController extends Controller
{
	/**
	 * Commentaires du document, du plus ancien au plus récent.
	 *
	 * @param Request $request Requête courante.
	 * @param Document $document Une version du document (404 sinon).
	 * @return JsonResponse
	 */
	public function comments(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('view', $document);
		/** @var User $user */
		$user = $request->user();
		$comments = DocumentComment::query()
			->where('document_id', $document->groupId())
			->with('author')
			->orderBy('created_at')
			->orderBy('id')
			->get();

		return new JsonResponse(['data' => $comments->map(fn (DocumentComment $comment) => $this->present($comment, $document, $user))->all()]);
	}

	/**
	 * Ajoute un commentaire.
	 *
	 * @param Request $request Requête portant `body`.
	 * @param Document $document Une version du document (404 sinon).
	 * @return JsonResponse
	 */
	public function comment(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('view', $document);
		$valid = $request->validate(['body' => ['required', 'string', 'max:2000']]);
		/** @var User $user */
		$user = $request->user();

		$comment = new DocumentComment(['body' => trim($valid['body'])]);
		$comment->tenant_id = $document->tenant_id;
		$comment->document_id = $document->groupId();
		$comment->user_id = $user->id;
		$comment->save();

		return new JsonResponse(['data' => $this->present($comment->setRelation('author', $user), $document, $user)], 201);
	}

	/**
	 * Retire un commentaire : son auteur, ou la direction du test.
	 *
	 * @param Request $request Requête courante.
	 * @param DocumentComment $comment Commentaire résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function destroyComment(Request $request, DocumentComment $comment): JsonResponse
	{
		/** @var Document $document */
		$document = $comment->document;
		Gate::authorize('view', $document);
		/** @var User $user */
		$user = $request->user();
		abort_unless($this->canRemove($comment, $document, $user), 403);
		$comment->delete();

		return new JsonResponse(null, 204);
	}

	/**
	 * Remplace les mots-clés du document (liste complète, sans doublon,
	 * enregistrés en minuscules).
	 *
	 * @param Request $request Requête portant `keywords`.
	 * @param Document $document Une version du document (404 sinon).
	 * @return JsonResponse
	 */
	public function keywords(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('view', $document);
		$valid = $request->validate([
			'keywords' => ['present', 'array', 'max:20'],
			'keywords.*' => ['string', 'min:1', 'max:40'],
		]);
		/** @var list<string> $received */
		$received = $valid['keywords'];
		$keywords = collect($received)
			->map(fn (string $keyword) => mb_strtolower(trim($keyword)))
			->filter(fn (string $keyword) => $keyword !== '')
			->unique()
			->sort()
			->values();
		$group = $document->groupId();
		$before = DocumentKeyword::query()->where('document_id', $group)->orderBy('keyword')->pluck('keyword')->all();

		DB::transaction(function () use ($keywords, $group, $document): void {
			DocumentKeyword::query()->where('document_id', $group)->delete();
			foreach ($keywords as $keyword) {
				$entry = new DocumentKeyword(['keyword' => $keyword]);
				$entry->tenant_id = $document->tenant_id;
				$entry->document_id = $group;
				$entry->save();
			}
		});
		app(AuditLog::class)->record(AuditAction::DocumentUpdated, $document, before: ['keywords' => $before], after: ['keywords' => $keywords->all()]);

		return new JsonResponse(['data' => ['keywords' => $keywords->all()]]);
	}

	/**
	 * Vrai si l'utilisateur peut retirer le commentaire.
	 *
	 * @param DocumentComment $comment Commentaire.
	 * @param Document $document Document commenté.
	 * @param User $user Utilisateur courant.
	 * @return bool
	 */
	private function canRemove(DocumentComment $comment, Document $document, User $user): bool
	{
		/** @var PenetrationTest $test */
		$test = $document->test;

		return $comment->user_id === $user->id || PenetrationTestPolicy::manages($user, $user->roleIn($test->tenant_id));
	}

	/**
	 * Présente un commentaire.
	 *
	 * @param DocumentComment $comment Commentaire.
	 * @param Document $document Document commenté.
	 * @param User $user Utilisateur courant.
	 * @return array<string, mixed>
	 */
	private function present(DocumentComment $comment, Document $document, User $user): array
	{
		return [
			'id' => $comment->id,
			'body' => $comment->body,
			'author' => $comment->author?->name,
			'can_delete' => $this->canRemove($comment, $document, $user),
			'created_at' => $comment->created_at->toIso8601ZuluString(),
		];
	}
}
