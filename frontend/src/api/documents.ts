/**
 * GED chiffrée d'un test (ged-chiffree-3, 11.11, 13.01) : types renvoyés par
 * l'API et dépôt d'une preuve par session de téléversement.
 *
 * Le fichier est chiffré dans un Worker pour l'équipe du test (trousseau
 * d'équipe, 13.05). La session s'ouvre avec les métadonnées et les liens ; le
 * blob part par parties de 16 Mio pendant le chiffrement ; la finalisation
 * porte la taille, le hash et le trousseau, connus seulement à la fin, que le
 * serveur vérifie avant de rendre le document visible. En cas d'échec, la
 * session est abandonnée pour ne pas laisser de blob partiel.
 */
import { encryptEvidenceFile } from '../crypto'
import { SCHEMA_CRYPTO } from '../crypto/protocol'
import { deleteJson, getJson, postForm, postJson } from './client'
import { fetchMembers } from './testMembers'

/** Types d'objets auxquels une preuve se rattache en V1. */
export type DocumentLinkType = 'test' | 'phase' | 'vulnerability'

/** Lien d'un document vers un objet du test. */
export interface DocumentLink {
	type: DocumentLinkType
	id: string
}

/** Document de la GED (GET /api/v1/tests/{id}/documents). */
export interface EvidenceDocument {
	id: string
	test_id: string
	name: string
	mime: string
	plain_size: number
	cipher_size: number | null
	/** SHA-256 du blob chiffré, en hexadécimal ; null pendant le dépôt. */
	cipher_hash: string | null
	schema_crypto: string
	status: 'uploading' | 'ready'
	owner: string | null
	links: DocumentLink[]
	/** Vrai si l'utilisateur détient une entrée du trousseau (lisible). */
	has_key: boolean
	created_at: string
}

/** Erreur levée quand l'équipe du test n'a aucun membre doté d'une clé. */
export class NoTeamKeyError extends Error {}

/**
 * Documents visibles d'un test, du plus récent au plus ancien.
 *
 * @param testId Identifiant (ULID) du test.
 * @returns Les documents prêts.
 */
export async function fetchDocuments(testId: string): Promise<EvidenceDocument[]> {
	return (await getJson<{ data: EvidenceDocument[] }>(`/tests/${encodeURIComponent(testId)}/documents`)).data
}

/**
 * Chiffre et dépose une preuve pour l'équipe du test.
 *
 * @param testId Identifiant du test.
 * @param file Fichier choisi par l'utilisateur.
 * @param links Objets du test auxquels rattacher la preuve.
 * @param onProgress Octets chiffrés envoyés, pour la barre de progression.
 * @returns Le document finalisé.
 */
export async function uploadEvidence(
	testId: string,
	file: File,
	links: DocumentLink[],
	onProgress: (sent: number) => void = () => {},
): Promise<EvidenceDocument> {
	const recipients = (await fetchMembers(testId))
		.filter((member) => member.public_key !== null && member.key_fingerprint !== null)
		.map((member) => ({ userId: member.user_id, publicKey: member.public_key as string, fingerprint: member.key_fingerprint as string }))
	if (recipients.length === 0) {
		throw new NoTeamKeyError()
	}

	const session = (await postJson<{ data: EvidenceDocument }>(`/tests/${encodeURIComponent(testId)}/documents`, {
		name: file.name,
		mime: file.type || 'application/octet-stream',
		plain_size: file.size,
		schema_crypto: SCHEMA_CRYPTO,
		links,
	})).data
	const base = `/documents/${encodeURIComponent(session.id)}`

	try {
		let sent = 0
		const result = await encryptEvidenceFile(file, recipients, async (part, index) => {
			const form = new FormData()
			form.append('part', new Blob([part as BlobPart]), 'partie.bin')
			await postForm(`${base}/parts/${index}`, form)
			sent += part.byteLength
			onProgress(sent)
		})

		return (await postJson<{ data: EvidenceDocument }>(`${base}/complete`, {
			cipher_size: result.cipherSize,
			cipher_hash: result.cipherHash,
			keyring: result.keyring.map((entry) => ({ user_id: entry.userId, pkesk: entry.pkesk })),
		})).data
	} catch (error) {
		// Abandon de la session : pas de blob partiel laissé sur le serveur. Une
		// finalisation refusée a déjà supprimé le dépôt (404, ignoré).
		await deleteJson(`${base}/upload`).catch(() => null)
		throw error
	}
}
