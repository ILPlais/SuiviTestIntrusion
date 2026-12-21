<?php

namespace App\Enums;

/**
 * Résultat d'une tâche (deroulement-1, 11.08 « Résultat ») : ce que le test a
 * montré, distinct du statut. Obligatoire pour passer à Terminée ; une tâche
 * abandonnée n'en a pas.
 */
enum TaskResult: string
{
	/** Vulnérable : au moins une vulnérabilité liée est exigée. */
	case Vulnerable = 'vulnerable';

	/** Non vulnérable. */
	case NotVulnerable = 'not_vulnerable';

	/** Non applicable : l'élément visé est absent (aucun formulaire d'authentification…). */
	case NotApplicable = 'not_applicable';

	/** Non concluant : le test a été mené sans permettre de conclure. */
	case Inconclusive = 'inconclusive';
}
