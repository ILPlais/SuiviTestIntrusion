<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLog;
use App\Enums\AuditAction;
use App\Enums\DocumentStatus;
use App\Enums\ShareRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentAccess;
use App\Models\KeyringEntry;
use App\Models\ShareRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Révocation de l'accès à un document (ged-chiffree-6, 11.11, 13.05).
 *
 * - Douce : l'ACL, l'entrée de trousseau et les demandes en attente du compte
 *   sont supprimées. Le blob ne change pas : si le compte a gardé la CEK (ou
 *   le clair), il peut encore lire une copie du blob ; la SPA l'en avertit.
 * - Forte (par défaut) : en plus, le navigateur du révocateur, détenteur de
 *   la clé, rechiffre le document avec une nouvelle CEK pour les détenteurs
 *   restants et le redépose par une session de remplacement ; à sa
 *   finalisation, le nouveau blob et le nouveau trousseau remplacent les
 *   anciens (DocumentController::complete).
 *
 * La révocation d'un membre de l'équipe relève du départ d'un utilisateur
 * (ged-chiffree-9) : seuls les accès ouverts par une ACL se révoquent ici.
 */
class DocumentRevocationController extends Controller
{
	/**
	 * Révoque l'accès d'un compte ; en mode fort, ouvre la session de
	 * remplacement et rend les clés publiques des détenteurs restants.
	 *
	 * @param Request $request Requête portant `user_id` et `mode` (strong, soft).
	 * @param Document $document Document résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function store(Request $request, Document $document): JsonResponse
	{
		Gate::authorize('revoke', $document);
		$valid = $request->validate([
			'user_id' => ['required', 'integer'],
			'mode' => ['required', Rule::in(['strong', 'soft'])],
		]);
		/** @var User $actor */
		$actor = $request->user();
		$userId = (int) $valid['user_id'];
		$strong = $valid['mode'] === 'strong';

		$access = DocumentAccess::query()->where('document_id', $document->id)->where('user_id', $userId)->first();
		if (! $access instanceof DocumentAccess) {
			throw ValidationException::withMessages(['user_id' => [__('validation.custom.user_id.not_revocable')]]);
		}
		// Le rechiffrement se fait dans le navigateur du révocateur : il doit détenir la CEK.
		if ($strong && ! $document->keyring()->where('user_id', $actor->id)->exists()) {
			throw ValidationException::withMessages(['mode' => [__('validation.custom.mode.not_holder')]]);
		}

		$replacement = DB::transaction(function () use ($document, $access, $userId, $strong, $actor): ?Document {
			$access->delete();
			KeyringEntry::query()->where('document_id', $document->id)->where('user_id', $userId)->delete();
			ShareRequest::query()
				->where('document_id', $document->id)
				->where('beneficiary_id', $userId)
				->where('status', ShareRequestStatus::Pending)
				->delete();

			return $strong ? $this->openReplacement($document, $actor) : null;
		});
		app(AuditLog::class)->record(AuditAction::DocumentRevoked, $document, after: ['user_id' => $userId, 'mode' => $valid['mode']]);

		if (! $replacement instanceof Document) {
			return new JsonResponse(['data' => ['mode' => 'soft']]);
		}

		$holders = User::query()
			->whereIn('id', $document->keyring()->pluck('user_id'))
			->whereNotNull('public_key')
			->orderBy('id')
			->get();

		return new JsonResponse(['data' => [
			'mode' => 'strong',
			'replacement' => [
				'id' => $replacement->id,
				'part_size' => (int) config('suivi.ged.part_size'),
			],
			'recipients' => $holders->map(fn (User $user) => [
				'user_id' => $user->id,
				'public_key' => $user->public_key,
				'key_fingerprint' => $user->key_fingerprint,
			])->values()->all(),
		]], 201);
	}

	/**
	 * Ouvre la session de téléversement qui remplacera le blob du document.
	 * Une session de remplacement abandonnée est purgée comme un dépôt
	 * inachevé ; l'ACL reste alors révoquée (révocation douce de fait).
	 *
	 * @param Document $document Document à rechiffrer.
	 * @param User $actor Révocateur, détenteur de la CEK.
	 * @return Document
	 */
	private function openReplacement(Document $document, User $actor): Document
	{
		// Une seule session de remplacement à la fois par document.
		Document::query()->where('replaces_id', $document->id)->get()->each(function (Document $pending): void {
			$pending->deleteBlob();
			$pending->delete();
		});

		$replacement = new Document();
		$replacement->id = (string) Str::ulid();
		$replacement->tenant_id = $document->tenant_id;
		$replacement->test_id = $document->test_id;
		$replacement->owner_id = $document->owner_id;
		$replacement->created_by = $actor->id;
		$replacement->name = $document->name;
		$replacement->mime = $document->mime;
		$replacement->plain_size = $document->plain_size;
		$replacement->schema_crypto = $document->schema_crypto;
		$replacement->status = DocumentStatus::Uploading;
		$replacement->replaces_id = $document->id;
		$replacement->storage_path = sprintf(
			'%s/%s/%s/%s.bin',
			strtolower($document->tenant_id),
			strtolower($document->test_id),
			now()->format('Y/m'),
			strtolower($replacement->id),
		);
		$replacement->save();

		return $replacement;
	}
}
