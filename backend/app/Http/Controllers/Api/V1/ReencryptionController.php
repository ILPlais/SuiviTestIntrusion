<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentStatus;
use App\Enums\ShareRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\PenetrationTest;
use App\Models\ReencryptionItem;
use App\Models\ReencryptionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Rechiffrements à traiter après un départ ou une révocation forte
 * (ged-chiffree-9, 11.11, 13.05).
 *
 * Le serveur ne détient aucune clé : il liste aux détenteurs restants les
 * documents à rechiffrer (nouvelle CEK, trousseau sans le partant), ouvre pour
 * chacun une session de remplacement, et la finalisation de cette session
 * (DocumentController::complete) solde l'élément. Une session qui échoue dans
 * le navigateur laisse l'élément en attente : il se relance d'ici (suivi du
 * sprint 7). La demande va d'abord au propriétaire du document ; la relance
 * quotidienne (`suivi:remind-reencryptions`) l'ouvre ensuite à tous les
 * détenteurs et la signale au chef de projet dans l'avancement.
 */
class ReencryptionController extends Controller
{
	/**
	 * Documents que l'utilisateur peut rechiffrer (il en détient la CEK), et,
	 * pour le chef de projet et l'administrateur, l'avancement des demandes.
	 *
	 * @param Request $request Requête courante.
	 * @param PenetrationTest $test Test résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function index(Request $request, PenetrationTest $test): JsonResponse
	{
		Gate::authorize('viewAny', [Document::class, $test]);
		/** @var User $user */
		$user = $request->user();

		$items = ReencryptionItem::query()
			->whereNull('completed_at')
			->whereHas('request', fn (Builder $query) => $query->where('test_id', $test->id)->where('status', ShareRequestStatus::Pending))
			->whereHas('document', fn (Builder $query) => $query
				->where('status', DocumentStatus::Ready)
				->whereHas('keyring', fn (Builder $keyring) => $keyring->where('user_id', $user->id)))
			->with('request.departedUser', 'document')
			->orderBy('created_at')
			->get()
			// Adressée d'abord au propriétaire, puis à tous les détenteurs après
			// une relance, ou d'emblée si le propriétaire ne détient plus la CEK.
			->filter(fn (ReencryptionItem $item) => $this->addressedTo($item, $user));

		$progress = null;
		if (Gate::allows('supervise', [Document::class, $test])) {
			$progress = ReencryptionRequest::query()
				->where('test_id', $test->id)
				->where('status', ShareRequestStatus::Pending)
				->withCount(['items', 'items as done_count' => fn (Builder $query) => $query->whereNotNull('completed_at')])
				->with('departedUser')
				->orderBy('created_at')
				->get()
				->map(fn (ReencryptionRequest $pending) => [
					'id' => $pending->id,
					'reason' => $pending->reason->value,
					'departed' => $pending->departedUser?->name,
					'total' => (int) $pending->getAttribute('items_count'),
					'done' => (int) $pending->getAttribute('done_count'),
					'reminders' => $pending->reminders,
					'created_at' => $pending->created_at->toIso8601String(),
				])->values()->all();
		}

		return new JsonResponse([
			'data' => $items->map(fn (ReencryptionItem $item) => $this->present($item))->values()->all(),
			'meta' => ['progress' => $progress],
		]);
	}

	/**
	 * Ouvre (ou relance) la session de remplacement d'un document à
	 * rechiffrer ; renvoie la session et les clés publiques des détenteurs
	 * restants, destinataires de la nouvelle CEK.
	 *
	 * @param Request $request Requête courante.
	 * @param ReencryptionItem $item Élément résolu à travers le filtre (404 sinon).
	 * @return JsonResponse
	 */
	public function replacement(Request $request, ReencryptionItem $item): JsonResponse
	{
		/** @var User $user */
		$user = $request->user();
		/** @var Document $document */
		$document = $item->document;
		/** @var ReencryptionRequest $pending */
		$pending = $item->request;
		/** @var PenetrationTest $test */
		$test = $document->test;
		Gate::authorize('viewAny', [Document::class, $test]);
		abort_if($item->completed_at !== null || $pending->status !== ShareRequestStatus::Pending, 409);
		abort_if($document->status !== DocumentStatus::Ready, 409);
		// Seul un détenteur peut déchiffrer l'ancien blob pour le rechiffrer.
		abort_unless($document->keyring()->where('user_id', $user->id)->exists(), 403);

		$replacement = Document::openReplacement($document, $user);

		return new JsonResponse(['data' => [
			'replacement' => [
				'id' => $replacement->id,
				'part_size' => (int) config('suivi.ged.part_size'),
			],
			'recipients' => $document->holderRecipients(),
		]], 201);
	}

	/**
	 * Vrai si l'élément est adressé au détenteur : propriétaire du document,
	 * ou tout détenteur après une relance ou quand le propriétaire ne détient
	 * plus la CEK (désaffecté, parti).
	 *
	 * @param ReencryptionItem $item Élément en attente.
	 * @param User $holder Détenteur de la CEK.
	 * @return bool
	 */
	private function addressedTo(ReencryptionItem $item, User $holder): bool
	{
		/** @var Document $document */
		$document = $item->document;
		/** @var ReencryptionRequest $pending */
		$pending = $item->request;

		return $document->owner_id === $holder->id
			|| $pending->reminders > 0
			|| ! $document->keyring()->where('user_id', $document->owner_id)->exists();
	}

	/**
	 * Présente un élément au détenteur.
	 *
	 * @param ReencryptionItem $item Élément en attente.
	 * @return array<string, mixed>
	 */
	private function present(ReencryptionItem $item): array
	{
		/** @var ReencryptionRequest $pending */
		$pending = $item->request;
		/** @var Document $document */
		$document = $item->document;

		return [
			'id' => $item->id,
			'request_id' => $pending->id,
			'reason' => $pending->reason->value,
			'departed' => $pending->departedUser?->name,
			'reminders' => $pending->reminders,
			'document' => [
				'id' => $document->id,
				'name' => $document->name,
				'plain_size' => $document->plain_size,
				'cipher_size' => $document->cipher_size,
			],
			'created_at' => $pending->created_at->toIso8601String(),
		];
	}
}
