<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\ShareRequestStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Demande de partage de CEK (ged-chiffree-5, 11.11, 13.05) : un détenteur la
 * confirme dans son navigateur, après avoir vu l'empreinte de la clé du
 * bénéficiaire. Sans document, c'est un partage groupé de tout le test.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property string|null $document_id
 * @property int $beneficiary_id
 * @property int|null $requested_by
 * @property ShareRequestStatus $status
 * @property int|null $completed_by
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class ShareRequest extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Ouvre une demande, sauf si une demande en attente couvre déjà le même
	 * bénéficiaire et la même portée (document ou test entier).
	 *
	 * @param PenetrationTest $test Test concerné.
	 * @param Document|null $document Document, ou null pour un partage groupé.
	 * @param User $beneficiary Compte à qui partager.
	 * @param User $requester Auteur de la demande (ACL accordée, affectation).
	 * @return self
	 */
	public static function open(PenetrationTest $test, ?Document $document, User $beneficiary, User $requester): self
	{
		$existing = static::query()
			->where('test_id', $test->id)
			->where('beneficiary_id', $beneficiary->id)
			->where('status', ShareRequestStatus::Pending)
			->where('document_id', $document?->id)
			->first();
		if ($existing instanceof self) {
			return $existing;
		}

		$request = new self();
		$request->tenant_id = $test->tenant_id;
		$request->test_id = $test->id;
		$request->document_id = $document?->id;
		$request->beneficiary_id = $beneficiary->id;
		$request->requested_by = $requester->id;
		$request->status = ShareRequestStatus::Pending;
		$request->save();

		return $request;
	}

	/**
	 * Documents de la demande dont le bénéficiaire n'a pas encore la CEK.
	 *
	 * @return Collection<int, Document>
	 */
	public function missingDocuments(): Collection
	{
		return Document::query()
			->where('test_id', $this->test_id)
			->where('status', DocumentStatus::Ready)
			->when($this->document_id !== null, fn ($query) => $query->whereKey($this->document_id))
			->whereDoesntHave('keyring', fn ($query) => $query->where('user_id', $this->beneficiary_id))
			->orderBy('created_at')
			->get();
	}

	/**
	 * Bénéficiaire.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function beneficiary(): BelongsTo
	{
		return $this->belongsTo(User::class, 'beneficiary_id');
	}

	/**
	 * Test concerné.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Conversions des colonnes.
	 *
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'status' => ShareRequestStatus::class,
			'completed_at' => 'datetime',
		];
	}
}
