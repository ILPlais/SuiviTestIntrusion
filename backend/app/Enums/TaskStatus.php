<?php

namespace App\Enums;

/**
 * Statut d'une tâche (deroulement-1, 11.08 « Statuts d'une tâche »).
 *
 * Les transitions suivent le tableau du CDC : transitions() en donne les
 * destinations. Le motif est obligatoire pour Bloquée et Abandonnée ; le
 * passage à Vérifiée et la réouverture d'une tâche vérifiée sont réservés au
 * chef de projet (TaskPolicy::verify()).
 */
enum TaskStatus: string
{
	/** À faire : prévue, pas encore commencée. */
	case Todo = 'todo';

	/** En cours : un assigné y travaille. */
	case InProgress = 'in_progress';

	/** Bloquée : en attente d'un accès, d'une réponse du client ; motif obligatoire. */
	case Blocked = 'blocked';

	/** Terminée : travail achevé, résultat saisi. */
	case Done = 'done';

	/** Vérifiée : relue et validée par le chef de projet. */
	case Verified = 'verified';

	/** Abandonnée : test non mené ; motif obligatoire, pas de résultat. */
	case Abandoned = 'abandoned';

	/**
	 * Statuts atteignables depuis celui-ci (11.08).
	 *
	 * @return list<self>
	 */
	public function transitions(): array
	{
		return match ($this) {
			self::Todo => [self::InProgress, self::Blocked, self::Abandoned],
			self::InProgress => [self::Blocked, self::Done, self::Abandoned],
			self::Blocked => [self::Todo, self::InProgress, self::Abandoned],
			self::Done => [self::Verified, self::InProgress],
			self::Verified => [self::InProgress],
			self::Abandoned => [self::Todo],
		};
	}

	/**
	 * Statuts d'une tâche dont le travail reste à mener (deroulement-2) : seule
	 * une tâche ouverte se prend ou se signale comme à réattribuer.
	 *
	 * @return list<self>
	 */
	public static function open(): array
	{
		return [self::Todo, self::InProgress, self::Blocked];
	}

	/**
	 * Vrai si le travail de la tâche reste à mener.
	 *
	 * @return bool
	 */
	public function isOpen(): bool
	{
		return in_array($this, self::open(), true);
	}

	/**
	 * Vrai si la tâche peut passer de ce statut à l'autre.
	 *
	 * @param self $to Statut visé.
	 * @return bool
	 */
	public function canBecome(self $to): bool
	{
		return in_array($to, $this->transitions(), true);
	}

	/**
	 * Vrai si le passage de ce statut à l'autre est réservé au chef de
	 * projet : validation d'une tâche terminée, réouverture d'une tâche vérifiée.
	 *
	 * @param self $to Statut visé.
	 * @return bool
	 */
	public function needsProjectManager(self $to): bool
	{
		return $to === self::Verified || $this === self::Verified;
	}

	/**
	 * Vrai si le passage de ce statut à l'autre exige un motif ou un
	 * commentaire : blocage, abandon, réouverture d'une tâche vérifiée.
	 *
	 * @param self $to Statut visé.
	 * @return bool
	 */
	public function needsReason(self $to): bool
	{
		return $to === self::Blocked || $to === self::Abandoned || $this === self::Verified;
	}
}
