/**
 * Objectifs d'un test (engagement-6, 11.08) : types renvoyés par l'API et
 * appels. Un objectif est numéroté O-1, O-2… dans son test ; un numéro
 * supprimé n'est jamais réattribué. Les tâches (deroulement-2) s'y rattachent.
 */
import { deleteJson, getJson, patchJson, postJson } from './client'

/** Objectif d'un test (GET /api/v1/tests/{id}/objectives). */
export interface Objective {
	id: string
	test_id: string
	number: number
	/** Référence affichée : « O-1 ». */
	reference: string
	title: string
	description: string | null
	created_at: string
	updated_at: string
	/** Vrai si l'utilisateur peut modifier les objectifs (équipe du test). */
	can_manage: boolean
}

/** Champs saisis d'un objectif. */
export interface ObjectiveFields {
	title: string
	description: string | null
}

/**
 * Objectifs du test, par numéro.
 *
 * @param testId Identifiant du test.
 * @returns Les objectifs.
 */
export async function fetchObjectives(testId: string): Promise<Objective[]> {
	return (await getJson<{ data: Objective[] }>(`/tests/${encodeURIComponent(testId)}/objectives`)).data
}

/**
 * Déclare un objectif ; il reçoit le numéro suivant.
 *
 * @param testId Identifiant du test.
 * @param fields Titre et description.
 * @returns L'objectif créé.
 */
export async function createObjective(testId: string, fields: ObjectiveFields): Promise<Objective> {
	return (await postJson<{ data: Objective }>(`/tests/${encodeURIComponent(testId)}/objectives`, fields)).data
}

/**
 * Modifie un objectif ; son numéro ne change pas.
 *
 * @param id Identifiant de l'objectif.
 * @param fields Titre et description.
 * @returns L'objectif à jour.
 */
export async function updateObjective(id: string, fields: ObjectiveFields): Promise<Objective> {
	return (await patchJson<{ data: Objective }>(`/objectives/${encodeURIComponent(id)}`, fields)).data
}

/**
 * Supprime un objectif.
 *
 * @param id Identifiant de l'objectif.
 */
export async function deleteObjective(id: string): Promise<void> {
	await deleteJson(`/objectives/${encodeURIComponent(id)}`)
}
