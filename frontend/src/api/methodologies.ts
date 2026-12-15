/**
 * Méthodologies d'un test (engagement-6, 11.13) : catalogue, méthodologies
 * déclarées et correspondance avec les phases internes du test.
 *
 * Le catalogue vient du serveur ; une méthodologie déclarée garde le nom, la
 * version et la date recopiés à la sélection, et son état de maintenance est
 * relu dans le catalogue : une méthodologie qui n'est plus maintenue ou plus
 * révisée est signalée par une alerte.
 */
import { deleteJson, getJson, patchJson, postJson } from './client'

/** Entrée du catalogue ; `other` désigne une méthodologie libre. */
export type MethodologyCode = 'ptes' | 'owasp_wstg' | 'owasp_mastg' | 'passi' | 'nist_sp_800_115' | 'osstmm' | 'other'

/** État de maintenance d'une méthodologie du catalogue. */
export type MethodologyMaintenance = 'active' | 'not_revised' | 'unmaintained'

/** Entrée du catalogue (GET /api/v1/methodologies). */
export interface CatalogMethodology {
	code: MethodologyCode
	name: string
	version: string | null
	published: string | null
	url: string | null
	/** Null pour « Autre ». */
	maintenance: MethodologyMaintenance | null
	/** Correspondance proposée, indexée par code de phase. */
	phase_mapping: Record<string, string>
}

/** Méthodologie déclarée pour un test (GET /api/v1/tests/{id}/methodologies). */
export interface TestMethodology {
	id: string
	test_id: string
	code: MethodologyCode
	name: string
	version: string | null
	published: string | null
	url: string | null
	maintenance: MethodologyMaintenance | null
	/** Étape de la méthodologie, indexée par identifiant de phase du test. */
	phase_mapping: Record<string, string>
	created_at: string
	updated_at: string
	/** Vrai si l'utilisateur peut modifier les méthodologies (équipe du test). */
	can_manage: boolean
}

/** Déclaration d'une méthodologie ; `name` n'est lu que pour « Autre ». */
export interface MethodologyDeclaration {
	code: MethodologyCode
	name?: string
	version?: string | null
	published?: string | null
}

/** Modification d'une méthodologie déclarée. */
export interface MethodologyChanges {
	name?: string
	version?: string | null
	published?: string | null
	phase_mapping?: Record<string, string> | null
}

/**
 * Vrai si la méthodologie doit être signalée : plus maintenue, ou plus révisée.
 *
 * @param methodology Méthodologie du catalogue ou déclarée.
 * @param methodology.maintenance État de maintenance.
 * @returns Vrai si une alerte s'impose.
 */
export function needsMaintenanceWarning(methodology: { maintenance: MethodologyMaintenance | null }): boolean {
	return methodology.maintenance === 'unmaintained' || methodology.maintenance === 'not_revised'
}

/**
 * Catalogue des méthodologies.
 *
 * @returns Les entrées, « Autre » en dernier.
 */
export async function fetchMethodologyCatalog(): Promise<CatalogMethodology[]> {
	return (await getJson<{ data: CatalogMethodology[] }>('/methodologies')).data
}

/**
 * Méthodologies déclarées pour le test, dans l'ordre de déclaration.
 *
 * @param testId Identifiant du test.
 * @returns Les méthodologies.
 */
export async function fetchMethodologies(testId: string): Promise<TestMethodology[]> {
	return (await getJson<{ data: TestMethodology[] }>(`/tests/${encodeURIComponent(testId)}/methodologies`)).data
}

/**
 * Déclare une méthodologie, avec la correspondance proposée par le catalogue.
 *
 * @param testId Identifiant du test.
 * @param declaration Entrée du catalogue, et libellé pour « Autre ».
 * @returns La méthodologie déclarée.
 */
export async function declareMethodology(testId: string, declaration: MethodologyDeclaration): Promise<TestMethodology> {
	return (await postJson<{ data: TestMethodology }>(`/tests/${encodeURIComponent(testId)}/methodologies`, declaration)).data
}

/**
 * Modifie une méthodologie déclarée (version, date, correspondance ; nom pour « Autre »).
 *
 * @param id Identifiant de la méthodologie déclarée.
 * @param changes Champs modifiés.
 * @returns La méthodologie à jour.
 */
export async function updateMethodology(id: string, changes: MethodologyChanges): Promise<TestMethodology> {
	return (await patchJson<{ data: TestMethodology }>(`/test-methodologies/${encodeURIComponent(id)}`, changes)).data
}

/**
 * Retire une méthodologie du test.
 *
 * @param id Identifiant de la méthodologie déclarée.
 */
export async function removeMethodology(id: string): Promise<void> {
	await deleteJson(`/test-methodologies/${encodeURIComponent(id)}`)
}
