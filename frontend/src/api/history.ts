/**
 * Historique des modifications métier (deroulement-5, 11.08) : champ, ancienne
 * et nouvelle valeur, auteur et date, pour le test, une tâche, une
 * vulnérabilité ou sa mesure. Réservé à l'équipe : l'API répond 403 au client
 * final. Les valeurs arrivent déjà débarrassées des secrets.
 */

import { getJson } from './client'

/** Type d'entité tracée. */
export type HistorySubjectType = 'test' | 'task' | 'vulnerability' | 'remediation' | 'execution'

/** Ligne de l'historique. */
export interface HistoryEntry {
	id: string
	subject_type: HistorySubjectType
	subject_id: string
	field: string
	old_value: string | null
	new_value: string | null
	author: string | null
	changed_at: string
}

/**
 * Historique d'une entité, du plus récent au plus ancien (200 lignes au plus).
 *
 * @param testId Test de l'entité.
 * @param type Type de l'entité.
 * @param subjectId Identifiant de l'entité (celui de la vulnérabilité pour une mesure).
 * @returns Les lignes de l'historique.
 */
export async function fetchHistory(testId: string, type: HistorySubjectType, subjectId: string): Promise<HistoryEntry[]> {
	const query = new URLSearchParams({ 'filter[subject_type]': type, 'filter[subject_id]': subjectId, limit: '200' })

	return (await getJson<{ data: HistoryEntry[] }>(`/tests/${encodeURIComponent(testId)}/history?${query.toString()}`)).data
}
