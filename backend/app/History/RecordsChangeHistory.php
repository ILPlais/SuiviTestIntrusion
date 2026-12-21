<?php

namespace App\History;

use App\Audit\AuditLog;
use App\Models\ChangeHistoryEntry;
use App\Models\Phase;
use App\Models\User;
use BackedEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Historique des modifications métier (deroulement-5, 11.08 « Collaboration »)
 * d'une entité principale : test, tâche, vulnérabilité, mesure.
 *
 * Branché sur l'événement `updated` d'Eloquent : toute écriture par le modèle
 * (fiche, changement de statut, verrou optimiste…) ajoute une ligne par champ
 * modifié, avec l'ancienne et la nouvelle valeur, l'auteur connecté et la date.
 * Les écritures directes en base (compteurs, `toBase()`) ne sont pas tracées :
 * elles ne portent pas de donnée métier. Un champ dont le nom désigne un
 * secret (AuditLog::isSecretField()) est masqué ; les colonnes de service et
 * celles que le modèle exclut (historyIgnored()) ne sont pas tracées.
 *
 * Le modèle fournit historyType() (type court de l'entité) et historyTestId()
 * (test de l'historique) ; il peut exclure des champs (historyIgnored()).
 */
trait RecordsChangeHistory
{
	/**
	 * Branche l'enregistrement de l'historique sur chaque mise à jour du modèle.
	 *
	 * @return void
	 */
	public static function bootRecordsChangeHistory(): void
	{
		static::updated(function (self $model): void {
			$model->recordHistory();
		});
	}

	/**
	 * Type court de l'entité dans l'historique (« test », « task »…).
	 *
	 * @return string
	 */
	abstract public function historyType(): string;

	/**
	 * Test auquel l'historique de l'entité est rattaché.
	 *
	 * @return string
	 */
	abstract public function historyTestId(): string;

	/**
	 * Identifiant de l'entité dans l'historique ; par défaut sa clé.
	 *
	 * @return string
	 */
	public function historySubjectId(): string
	{
		return (string) $this->getKey();
	}

	/**
	 * Champs propres au modèle à ne pas tracer (valeurs dérivées, compteurs).
	 *
	 * @return list<string>
	 */
	protected function historyIgnored(): array
	{
		return [];
	}

	/**
	 * Écrit une ligne par champ modifié par la dernière mise à jour. À appeler
	 * pendant l'événement `updated`, quand getChanges() reflète l'écriture et
	 * getRawOriginal() encore l'état précédent.
	 *
	 * @return void
	 */
	public function recordHistory(): void
	{
		$ignored = [...ChangeHistoryEntry::SERVICE_FIELDS, ...$this->historyIgnored()];
		$changes = array_diff_key($this->getChanges(), array_flip($ignored));
		if ($changes === []) {
			return;
		}
		// Test et auteur lus une fois pour toutes les lignes de l'écriture.
		$testId = $this->historyTestId();
		if ($testId === '') {
			return;
		}
		$actor = Auth::user() instanceof User ? Auth::user()->id : null;

		foreach ($changes as $field => $value) {
			$secret = AuditLog::isSecretField($field);
			$old = $this->getRawOriginal($field);
			$entry = new ChangeHistoryEntry([
				'subject_type' => $this->historyType(),
				'subject_id' => $this->historySubjectId(),
				'field' => $field,
				'old_value' => $secret ? ($old === null ? null : AuditLog::REDACTED) : $this->historyText($field, $old),
				'new_value' => $secret ? ($value === null ? null : AuditLog::REDACTED) : $this->historyText($field, $value),
			]);
			$entry->tenant_id = (string) $this->getAttribute('tenant_id');
			$entry->test_id = $testId;
			$entry->user_id = $actor;
			$entry->save();
		}
	}

	/**
	 * Écrit une ligne pour un changement qui ne passe pas par une colonne du
	 * modèle (assignés d'une tâche, liens) : valeurs déjà mises en texte.
	 *
	 * @param string $field Nom du champ affiché.
	 * @param string|null $old Ancienne valeur.
	 * @param string|null $new Nouvelle valeur.
	 * @return void
	 */
	public function recordHistoryValue(string $field, ?string $old, ?string $new): void
	{
		if ($old === $new) {
			return;
		}
		$entry = new ChangeHistoryEntry([
			'subject_type' => $this->historyType(),
			'subject_id' => $this->historySubjectId(),
			'field' => $field,
			'old_value' => $old,
			'new_value' => $new,
		]);
		$entry->tenant_id = (string) $this->getAttribute('tenant_id');
		$entry->test_id = $this->historyTestId();
		$entry->user_id = Auth::user() instanceof User ? Auth::user()->id : null;
		$entry->save();
	}

	/**
	 * Valeur lisible d'un champ, telle qu'elle est conservée : date en ISO 8601
	 * UTC, liste JSON jointe par des virgules, booléen en `true`/`false`,
	 * phase par son nom, compte par son nom ; texte tronqué au-delà de la
	 * longueur maximale.
	 *
	 * @param string $field Nom du champ.
	 * @param mixed $raw Valeur brute, telle qu'en base.
	 * @return string|null
	 */
	protected function historyText(string $field, mixed $raw): ?string
	{
		if ($raw === null) {
			return null;
		}
		if ($raw instanceof BackedEnum) {
			$raw = $raw->value;
		}
		$text = match (true) {
			$field === 'phase_id' => $this->phaseLabel((string) $raw),
			str_ends_with($field, '_by') => (string) (User::query()->whereKey($raw)->value('name') ?? $raw),
			$this->hasCast($field, ['datetime', 'immutable_datetime', 'date', 'immutable_date']) => Carbon::parse((string) $raw, 'UTC')->toIso8601ZuluString(),
			$this->hasCast($field, ['bool', 'boolean']) => (bool) $raw ? 'true' : 'false',
			$this->hasCast($field, ['array', 'json', 'collection']) => $this->listText($raw),
			default => is_scalar($raw) ? (string) $raw : (string) json_encode($raw),
		};

		return mb_strlen($text) > ChangeHistoryEntry::MAX_LENGTH ? mb_substr($text, 0, ChangeHistoryEntry::MAX_LENGTH).'…' : $text;
	}

	/**
	 * Liste JSON jointe par des virgules (identifiants CVE, ressources…).
	 *
	 * @param mixed $raw Valeur JSON brute, ou tableau.
	 * @return string
	 */
	private function listText(mixed $raw): string
	{
		$list = is_string($raw) ? json_decode($raw, true) : $raw;
		if (! is_array($list)) {
			return is_scalar($raw) ? (string) $raw : '';
		}

		return implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : (string) json_encode($item), $list));
	}

	/**
	 * Nom d'une phase : nom libre d'une phase ajoutée, sinon son code.
	 *
	 * @param string $id Identifiant de la phase.
	 * @return string
	 */
	private function phaseLabel(string $id): string
	{
		/** @var Phase|null $phase */
		$phase = Phase::query()->whereKey($id)->first(['id', 'code', 'name']);

		return $phase === null ? $id : ($phase->name ?? $phase->code->value);
	}
}
