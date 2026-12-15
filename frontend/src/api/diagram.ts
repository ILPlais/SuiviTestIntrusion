/**
 * Diagramme du réseau d'un test (engagement-6, 11.07) : la source Mermaid est
 * conservée telle quelle par le serveur ; elle n'est rendue que dans le
 * navigateur, en mode strict et assainie (render/mermaid.ts, 13.04).
 */
import { getJson, putJson } from './client'

/** Diagramme du test (GET /api/v1/tests/{id}/network-diagram). */
export interface NetworkDiagram {
	/** Source Mermaid, ou null si aucun diagramme n'est enregistré. */
	source: string | null
	/** Vrai si l'utilisateur peut modifier le diagramme (équipe du test). */
	can_manage: boolean
}

/** Taille maximale de la source, en caractères (même borne que le serveur). */
export const DIAGRAM_MAX_LENGTH = 50_000

/**
 * Chemin du diagramme d'un test.
 *
 * @param testId Identifiant du test.
 * @returns Le chemin relatif à /api/v1.
 */
function path(testId: string): string {
	return `/tests/${encodeURIComponent(testId)}/network-diagram`
}

/**
 * Diagramme du test.
 *
 * @param testId Identifiant du test.
 * @returns La source et le droit de la modifier.
 */
export async function fetchNetworkDiagram(testId: string): Promise<NetworkDiagram> {
	return (await getJson<{ data: NetworkDiagram }>(path(testId))).data
}

/**
 * Enregistre la source du diagramme ; une source vide l'efface.
 *
 * @param testId Identifiant du test.
 * @param source Source Mermaid.
 * @returns Le diagramme enregistré.
 */
export async function saveNetworkDiagram(testId: string, source: string): Promise<NetworkDiagram> {
	return (await putJson<{ data: NetworkDiagram }>(path(testId), { source })).data
}
