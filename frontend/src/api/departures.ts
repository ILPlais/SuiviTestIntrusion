/**
 * Départ d'un utilisateur (ged-chiffree-9, 11.11, 13.05) : rechiffrements à
 * traiter, documents à détenteur unique, transfert de propriété, purge et
 * impact d'un départ (suppression, incident, désaffectation).
 *
 * Le serveur retire aussitôt les accès du partant (révocation douce) et
 * demande le rechiffrement des documents des tests ouverts ; le navigateur
 * d'un détenteur le fait, document par document, comme une révocation forte.
 * Un rechiffrement échoué reste en attente et se relance depuis la liste.
 */
import { deleteJson, getJson, postJson } from './client'
import { reencryptDocument, type ReplacementSession } from './documents'

/** Raison d'une demande de rechiffrement. */
export type ReencryptionReason = 'deleted' | 'incident' | 'unassigned' | 'tenant_removed' | 'revocation'

/** Document à rechiffrer par l'utilisateur (GET /tests/{id}/reencryptions). */
export interface ReencryptionItem {
	id: string
	request_id: string
	reason: ReencryptionReason
	/** Compte parti, ou dont l'accès est révoqué. */
	departed: string | null
	reminders: number
	document: { id: string, name: string, plain_size: number, cipher_size: number | null }
	created_at: string
}

/** Avancement d'une demande, pour le chef de projet et l'administrateur. */
export interface ReencryptionProgress {
	id: string
	reason: ReencryptionReason
	departed: string | null
	total: number
	done: number
	reminders: number
	created_at: string
}

/** Document dont un seul compte détient la clé. */
export interface SoleHolderDocument {
	id: string
	name: string
	owner: string | null
	holder: string | null
}

/** Impact d'un départ, lu avant de confirmer. */
export interface DepartureImpact {
	/** Documents qui deviendront illisibles. */
	sole_holder_documents: { id: string, name: string, test_id: string, test: string | null }[]
	/** Tests ouverts (rechiffrement demandé) et validés (révocation douce seule). */
	tests: { open: number, validated: number }
}

/**
 * Documents à rechiffrer par l'utilisateur dans un test, et avancement des
 * demandes s'il dirige le test (null sinon).
 *
 * @param testId Identifiant du test.
 * @returns Éléments à traiter et avancement.
 */
export async function fetchReencryptions(testId: string): Promise<{ items: ReencryptionItem[], progress: ReencryptionProgress[] | null }> {
	const response = await getJson<{ data: ReencryptionItem[], meta: { progress: ReencryptionProgress[] | null } }>(
		`/tests/${encodeURIComponent(testId)}/reencryptions`,
	)

	return { items: response.data, progress: response.meta.progress }
}

/**
 * Rechiffre un document à traiter : le serveur ouvre (ou rouvre) la session
 * de remplacement, le navigateur déchiffre et rechiffre pour les détenteurs
 * restants ; la finalisation solde l'élément.
 *
 * @param item Élément à traiter.
 * @param onProgress Octets rechiffrés envoyés.
 */
export async function reencryptItem(item: ReencryptionItem, onProgress: (sent: number) => void = () => {}): Promise<void> {
	const session = (await postJson<{ data: ReplacementSession }>(`/reencryption-items/${encodeURIComponent(item.id)}/replacement`)).data
	await reencryptDocument(item.document.id, session, onProgress)
}

/**
 * Documents d'un test dont un seul compte détient la clé (chef de projet).
 *
 * @param testId Identifiant du test.
 * @returns Les documents à surveiller.
 */
export async function fetchSoleHolderDocuments(testId: string): Promise<SoleHolderDocument[]> {
	return (await getJson<{ data: SoleHolderDocument[] }>(`/tests/${encodeURIComponent(testId)}/sole-holder-documents`)).data
}

/**
 * Transfère la propriété d'un document à un autre détenteur.
 *
 * @param documentId Identifiant du document.
 * @param userId Nouveau propriétaire, détenteur de la clé.
 */
export async function transferOwnership(documentId: string, userId: number): Promise<void> {
	await postJson(`/documents/${encodeURIComponent(documentId)}/owner`, { user_id: userId })
}

/**
 * Purge un document : blob et trousseau effacés, définitivement.
 *
 * @param documentId Identifiant du document.
 */
export async function purgeDocument(documentId: string): Promise<void> {
	await deleteJson(`/documents/${encodeURIComponent(documentId)}`)
}

/**
 * Impact de la suppression ou de la désactivation pour incident d'un compte.
 *
 * @param userId Compte visé.
 * @returns L'impact sur les contenus chiffrés.
 */
export async function fetchUserDepartureImpact(userId: number): Promise<DepartureImpact> {
	return (await getJson<{ data: DepartureImpact }>(`/users/${userId}/departure-impact`)).data
}

/**
 * Impact de la désaffectation d'un membre de l'équipe d'un test.
 *
 * @param testId Identifiant du test.
 * @param userId Membre visé.
 * @returns L'impact sur les contenus chiffrés du test.
 */
export async function fetchMemberDepartureImpact(testId: string, userId: number): Promise<DepartureImpact> {
	return (await getJson<{ data: DepartureImpact }>(`/tests/${encodeURIComponent(testId)}/members/${userId}/departure-impact`)).data
}
