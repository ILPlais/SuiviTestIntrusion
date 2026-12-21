<?php

namespace App\Http\Controllers\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * Dates prévues d'un test (engagement-2) ou d'une tâche (deroulement-1) :
 * conversion en UTC (13.07), plage acceptée et ordre du début et de la fin.
 */
trait NormalizesPlannedDates
{
	/**
	 * Convertit en UTC les dates prévues envoyées et vérifie leur ordre, en
	 * tenant compte des dates déjà enregistrées lors d'une modification.
	 *
	 * @param array<string, mixed> $valid Champs validés (`planned_start`, `planned_end` facultatifs).
	 * @param CarbonInterface|null $currentStart Début prévu enregistré.
	 * @param CarbonInterface|null $currentEnd Fin prévue enregistrée.
	 * @return array<string, mixed> Champs validés, dates converties.
	 *
	 * @throws ValidationException Date hors plage, ou fin avant le début.
	 */
	private function normalizePlannedDates(array $valid, ?CarbonInterface $currentStart = null, ?CarbonInterface $currentEnd = null): array
	{
		// Une date reçue avec un décalage (+02:00) est ramenée en UTC avant
		// l'enregistrement : la base ne garde pas le fuseau.
		// Plage bornée : une année extrême passerait la règle `date` mais serait
		// refusée par certains SGBD (DATETIME de MySQL), soit une erreur 500.
		foreach (['planned_start', 'planned_end'] as $field) {
			if (array_key_exists($field, $valid) && $valid[$field] !== null) {
				$date = Date::parse($valid[$field])->utc();
				if ($date->year < 2000 || $date->year > 2099) {
					throw ValidationException::withMessages([$field => [__('validation.custom.planned.range')]]);
				}
				$valid[$field] = $date;
			}
		}

		$start = array_key_exists('planned_start', $valid) ? $valid['planned_start'] : $currentStart;
		$end = array_key_exists('planned_end', $valid) ? $valid['planned_end'] : $currentEnd;
		if ($start instanceof CarbonInterface && $end instanceof CarbonInterface && $end->lt($start)) {
			// L'erreur porte sur le champ envoyé : seul le début peut avoir été modifié.
			$field = array_key_exists('planned_end', $valid) ? 'planned_end' : 'planned_start';
			throw ValidationException::withMessages([$field => [__('validation.custom.planned_end.before_start')]]);
		}

		return $valid;
	}
}
