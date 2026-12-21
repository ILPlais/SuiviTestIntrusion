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
 *
 * Partage piloté par ACL (ged-chiffree-5) : un chef de projet ouvre un
 * document à un compte, ce qui crée une demande ; un détenteur la confirme
 * après avoir vérifié hors bande l'empreinte du bénéficiaire, et son Worker
 * chiffre les CEK pour lui.
 *
 * Révocation (ged-chiffree-6) : douce, l'accès et l'entrée de trousseau sont
 * retirés ; forte (par défaut), le navigateur du révocateur déchiffre le
 * document, le rechiffre avec une nouvelle CEK pour les détenteurs restants et
 * le redépose par une session de remplacement.
 *
 * Contrôle des fichiers (ged-chiffree-7, 13.08) : la liste porte la politique de
 * dépôt ; le navigateur envoie le type réel reconnu et l'indicateur
 * d'exécutable, et signale ses refus au serveur, qui les audite.
 *
 * Métadonnées et versions (ged-chiffree-8) : commentaires et mots-clés en
 * clair, recherche sur les métadonnées seules ; une nouvelle version est un
 * nouveau dépôt chiffré pour les détenteurs de la version courante, les
 * anciennes restant lisibles dans l'historique.
 */
import { decryptEvidenceFile, encryptEvidenceFile, shareEvidenceKeysWith } from '../crypto'
import { SCHEMA_CRYPTO } from '../crypto/protocol'
import { API_BASE, deleteJson, getJson, postForm, postJson, putJson } from './client'
import { fetchMembers } from './testMembers'
import type { FileCheck, RejectionReason, UploadPolicy } from '../utils/fileCheck'

/**
 * Types d'objets auxquels une preuve se rattache en V1 ; « scope_object » est
 * le compte de test dont le document est le secret (engagement-7),
 * « tool_execution » l'exécution d'outil dont il porte le contenu (deroulement-6).
 */
export type DocumentLinkType = 'test' | 'phase' | 'vulnerability' | 'scope_object' | 'tool_execution'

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
	/** Étiquette « Contenu potentiellement malveillant » (13.08). */
	potentially_malicious: boolean
	/** Identifiant commun à toutes les versions (celui de la première). */
	group_id: string
	version: number
	/** Vrai pour une version remplacée par une plus récente. */
	superseded: boolean
	/** Mots-clés en clair, en minuscules. */
	keywords: string[]
	comments_count: number
	created_at: string
}

/** Commentaire d'un document (en clair). */
export interface DocumentComment {
	id: string
	body: string
	author: string | null
	can_delete: boolean
	created_at: string
}

/** Fiche d'un document : avec l'entrée de trousseau de l'utilisateur, ou null. */
export interface EvidenceDocumentDetail extends EvidenceDocument {
	pkesk: string | null
}

/** Erreur levée quand l'utilisateur ne détient pas la clé du document. */
export class NoDocumentKeyError extends Error {}

/** Erreur levée quand l'équipe du test n'a aucun membre doté d'une clé. */
export class NoTeamKeyError extends Error {}

/**
 * Documents visibles d'un test, du plus récent au plus ancien.
 *
 * @param testId Identifiant (ULID) du test.
 * @returns Les documents prêts.
 */
export async function fetchDocuments(testId: string): Promise<EvidenceDocument[]> {
	return (await fetchDocumentList(testId)).documents
}

/**
 * Documents visibles d'un test (dernière version), politique de dépôt (13.08)
 * et échéance de rétention (ged-chiffree-8).
 *
 * @param testId Identifiant (ULID) du test.
 * @param search Texte cherché dans les métadonnées (nom, type, mots-clés, commentaires).
 * @returns Les documents prêts, la politique de dépôt et l'échéance de rétention.
 */
export async function fetchDocumentList(testId: string, search = ''): Promise<{ documents: EvidenceDocument[], policy: UploadPolicy, retentionUntil: string | null }> {
	const query = search.trim() === '' ? '' : `?search=${encodeURIComponent(search.trim())}`
	const response = await getJson<{ data: EvidenceDocument[], meta: { upload_policy: UploadPolicy, retention_until: string | null } }>(
		`/tests/${encodeURIComponent(testId)}/documents${query}`,
	)

	return { documents: response.data, policy: response.meta.upload_policy, retentionUntil: response.meta.retention_until }
}

/**
 * Historique des versions d'un document, de la plus récente à la plus ancienne.
 *
 * @param documentId Une version du document.
 * @returns Les versions lisibles par l'utilisateur.
 */
export async function fetchVersions(documentId: string): Promise<EvidenceDocument[]> {
	return (await getJson<{ data: EvidenceDocument[] }>(`/documents/${encodeURIComponent(documentId)}/versions`)).data
}

/**
 * Chiffre et dépose une nouvelle version, pour les détenteurs de la version
 * courante ; elle reprend les liens et les accès du document.
 *
 * @param documentId Version courante.
 * @param file Nouveau fichier.
 * @param check Contrôle du fichier, déjà accepté.
 * @param confirmMalicious Confirmation pour un exécutable ou une charge.
 * @param onProgress Octets chiffrés envoyés.
 * @returns La nouvelle version.
 */
export async function uploadVersion(
	documentId: string,
	file: File,
	check: Pick<FileCheck, 'type' | 'executable'>,
	confirmMalicious: boolean,
	onProgress: (sent: number) => void = () => {},
): Promise<EvidenceDocument> {
	const session = (await postJson<{ data: { id: string, recipients: ReplacementSession['recipients'] } }>(
		`/documents/${encodeURIComponent(documentId)}/versions`,
		{
			name: file.name,
			mime: check.type,
			plain_size: file.size,
			executable: check.executable,
			confirm_malicious: confirmMalicious,
			schema_crypto: SCHEMA_CRYPTO,
		},
	)).data

	return sendEncrypted(session.id, file, session.recipients.map((recipient) => ({
		userId: recipient.user_id,
		publicKey: recipient.public_key,
		fingerprint: recipient.key_fingerprint,
	})), onProgress)
}

/**
 * Commentaires d'un document.
 *
 * @param documentId Une version du document.
 * @returns Les commentaires, du plus ancien au plus récent.
 */
export async function fetchComments(documentId: string): Promise<DocumentComment[]> {
	return (await getJson<{ data: DocumentComment[] }>(`/documents/${encodeURIComponent(documentId)}/comments`)).data
}

/**
 * Ajoute un commentaire (en clair : aucun secret).
 *
 * @param documentId Une version du document.
 * @param body Texte du commentaire.
 * @returns Le commentaire enregistré.
 */
export async function addComment(documentId: string, body: string): Promise<DocumentComment> {
	return (await postJson<{ data: DocumentComment }>(`/documents/${encodeURIComponent(documentId)}/comments`, { body })).data
}

/**
 * Retire un commentaire.
 *
 * @param commentId Identifiant du commentaire.
 */
export async function deleteComment(commentId: string): Promise<void> {
	await deleteJson(`/document-comments/${encodeURIComponent(commentId)}`)
}

/**
 * Remplace les mots-clés d'un document.
 *
 * @param documentId Une version du document.
 * @param keywords Liste complète des mots-clés.
 * @returns Les mots-clés enregistrés (minuscules, sans doublon).
 */
export async function saveKeywords(documentId: string, keywords: string[]): Promise<string[]> {
	return (await putJson<{ data: { keywords: string[] } }>(`/documents/${encodeURIComponent(documentId)}/keywords`, { keywords })).data.keywords
}

/**
 * Signale au serveur un fichier refusé par les contrôles du navigateur, pour
 * l'audit : nom, taille, type reconnu et raison, jamais le contenu.
 *
 * @param testId Identifiant du test.
 * @param file Fichier refusé.
 * @param file.name Nom du fichier.
 * @param file.size Taille du clair.
 * @param type Type reconnu.
 * @param reason Raison du refus.
 */
export async function reportRejection(testId: string, file: { name: string, size: number }, type: string, reason: RejectionReason): Promise<void> {
	await postJson(`/tests/${encodeURIComponent(testId)}/documents/rejections`, {
		name: file.name,
		size: file.size,
		mime: type,
		reason,
	})
}

/**
 * Chiffre et dépose une preuve pour l'équipe du test.
 *
 * @param testId Identifiant du test.
 * @param file Fichier choisi par l'utilisateur.
 * @param links Objets du test auxquels rattacher la preuve.
 * @param check Contrôle du fichier (type réel, exécutable), déjà accepté.
 * @param confirmMalicious Confirmation de l'auteur pour un exécutable ou une charge.
 * @param onProgress Octets chiffrés envoyés, pour la barre de progression.
 * @returns Le document finalisé.
 */
export async function uploadEvidence(
	testId: string,
	file: File,
	links: DocumentLink[],
	check: Pick<FileCheck, 'type' | 'executable'>,
	confirmMalicious: boolean,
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
		// Type réel reconnu sur les premiers octets, jamais le type annoncé (13.08).
		mime: check.type,
		plain_size: file.size,
		executable: check.executable,
		confirm_malicious: confirmMalicious,
		schema_crypto: SCHEMA_CRYPTO,
		links,
	})).data

	return sendEncrypted(session.id, file, recipients, onProgress)
}

/**
 * Chiffre un clair dans le Worker et l'envoie dans une session de
 * téléversement ouverte, par parties, puis la finalise ; en cas d'échec, la
 * session est abandonnée pour ne pas laisser de blob partiel.
 *
 * @param sessionId Document en cours de dépôt (ou session de remplacement).
 * @param plain Clair à chiffrer.
 * @param recipients Destinataires de la CEK, clés et empreintes.
 * @param onProgress Octets chiffrés envoyés.
 * @returns Le document finalisé.
 */
async function sendEncrypted(
	sessionId: string,
	plain: Blob,
	recipients: { userId: number, publicKey: string, fingerprint: string }[],
	onProgress: (sent: number) => void,
): Promise<EvidenceDocument> {
	const base = `/documents/${encodeURIComponent(sessionId)}`

	try {
		let sent = 0
		const result = await encryptEvidenceFile(plain, recipients, async (part, index) => {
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

/**
 * Fiche d'un document.
 *
 * @param id Identifiant (ULID) du document.
 * @returns Métadonnées et entrée de trousseau de l'utilisateur.
 */
export async function fetchDocument(id: string): Promise<EvidenceDocumentDetail> {
	return (await getJson<{ data: EvidenceDocumentDetail }>(`/documents/${encodeURIComponent(id)}`)).data
}

/**
 * Déchiffre une preuve dans le Worker de session (ged-chiffree-4) : le blob est
 * lu, son hash vérifié, puis le clair rendu, typé application/octet-stream
 * (l'aperçu choisit lui-même le type affiché, 13.04).
 *
 * @param id Identifiant du document.
 * @returns La fiche et le clair.
 */
export async function openEvidence(id: string): Promise<{ document: EvidenceDocumentDetail, plain: Blob }> {
	const document = await fetchDocument(id)
	if (document.pkesk === null || document.cipher_hash === null) {
		throw new NoDocumentKeyError()
	}
	const plain = await decryptEvidenceFile(`${API_BASE}/documents/${encodeURIComponent(id)}/blob`, {
		schema: document.schema_crypto,
		cipherHash: document.cipher_hash,
		pkesk: document.pkesk,
	}, 'application/octet-stream')

	return { document, plain }
}

/**
 * Enregistre un clair sur le disque de l'utilisateur, sous son nom d'origine,
 * en application/octet-stream : jamais ouvert dans un onglet (13.04).
 *
 * @param plain Clair déchiffré.
 * @param name Nom d'origine du fichier.
 */
export function saveEvidence(plain: Blob, name: string): void {
	const url = URL.createObjectURL(new Blob([plain], { type: 'application/octet-stream' }))
	try {
		const link = window.document.createElement('a')
		link.href = url
		link.download = name
		link.rel = 'noopener'
		link.click()
	} finally {
		// Le téléchargement a déjà démarré : l'URL peut être libérée au tour suivant.
		setTimeout(() => URL.revokeObjectURL(url), 0)
	}
}

/** Compte ayant reçu l'accès à un document (ACL). */
export interface DocumentGrantee {
	user_id: number
	name: string | null
	/** Vrai si un détenteur lui a déjà partagé la CEK. */
	has_key: boolean
}

/** ACL d'un document et comptes de l'organisation auxquels l'ouvrir. */
export interface DocumentAccessList {
	granted: DocumentGrantee[]
	candidates: { user_id: number, name: string }[]
	/** Propriétaire du document (ged-chiffree-9). */
	owner_id: number | null
	/** Détenteurs de la clé : cibles du transfert de propriété. */
	holders: { user_id: number, name: string }[]
}

/** Demande de partage qu'un détenteur peut servir (GET /tests/{id}/share-requests). */
export interface ShareRequest {
	id: string
	/** « test » : partage groupé d'un membre affecté plus tard. */
	scope: 'document' | 'test'
	beneficiary: {
		user_id: number
		name: string
		public_key: string
		key_fingerprint: string
	}
	/** Documents à partager, avec l'entrée de trousseau du détenteur. */
	documents: { id: string, name: string, schema_crypto: string, pkesk: string }[]
	created_at: string
}

/**
 * ACL d'un document (chef de projet ou administrateur).
 *
 * @param id Identifiant du document.
 * @returns Accès accordés et comptes candidats.
 */
export async function fetchDocumentAccess(id: string): Promise<DocumentAccessList> {
	return (await getJson<{ data: DocumentAccessList }>(`/documents/${encodeURIComponent(id)}/access`)).data
}

/**
 * Ouvre un document à un compte de l'organisation : le serveur crée une
 * demande de partage de la CEK.
 *
 * @param id Identifiant du document.
 * @param userId Compte bénéficiaire.
 * @returns L'accès accordé (sans clé tant que le partage n'est pas fait).
 */
export async function grantDocumentAccess(id: string, userId: number): Promise<DocumentGrantee> {
	return (await postJson<{ data: DocumentGrantee }>(`/documents/${encodeURIComponent(id)}/access`, { user_id: userId })).data
}

/**
 * Demandes de partage du test que l'utilisateur peut servir.
 *
 * @param testId Identifiant du test.
 * @returns Les demandes en attente.
 */
export async function fetchShareRequests(testId: string): Promise<ShareRequest[]> {
	return (await getJson<{ data: ShareRequest[] }>(`/tests/${encodeURIComponent(testId)}/share-requests`)).data
}

/**
 * Sert une demande : le Worker de session vérifie l'empreinte de la clé du
 * bénéficiaire, chiffre chaque CEK pour lui, puis le serveur ajoute les
 * entrées de trousseau.
 *
 * @param request Demande confirmée par le détenteur.
 * @returns L'état de la demande et le nombre de documents restants.
 */
export async function serveShareRequest(request: ShareRequest): Promise<{ status: 'pending' | 'done', remaining: number }> {
	const entries = await shareEvidenceKeysWith(
		request.documents.map((document) => ({ id: document.id, schema: document.schema_crypto, pkesk: document.pkesk })),
		{ userId: request.beneficiary.user_id, publicKey: request.beneficiary.public_key, fingerprint: request.beneficiary.key_fingerprint },
	)

	return (await postJson<{ data: { status: 'pending' | 'done', remaining: number } }>(
		`/share-requests/${encodeURIComponent(request.id)}/complete`,
		{ entries: entries.map((entry) => ({ document_id: entry.documentId, pkesk: entry.pkesk })) },
	)).data
}

/**
 * Empreinte lisible à voix haute : groupes de quatre caractères en majuscules.
 *
 * @param fingerprint Empreinte hexadécimale.
 * @returns L'empreinte groupée.
 */
export function groupFingerprint(fingerprint: string): string {
	return fingerprint.toUpperCase().match(/.{1,4}/g)?.join(' ') ?? ''
}

/** Mode de révocation : forte par défaut (nouvelle CEK), douce sur avertissement. */
export type RevocationMode = 'strong' | 'soft'

/** Session de remplacement ouverte par le serveur et détenteurs restants. */
export interface ReplacementSession {
	replacement: { id: string, part_size: number }
	recipients: { user_id: number, public_key: string, key_fingerprint: string }[]
}

/** Réponse d'une révocation forte. */
interface StrongRevocation extends ReplacementSession {
	mode: 'strong'
}

/**
 * Rechiffre un document dans une session de remplacement : déchiffrement
 * dans le Worker, nouvelle CEK pour les détenteurs restants, redépôt sous le
 * même identifiant (ged-chiffree-6, ged-chiffree-9).
 *
 * @param documentId Document à rechiffrer (l'utilisateur en détient la clé).
 * @param session Session de remplacement et destinataires.
 * @param onProgress Octets rechiffrés envoyés.
 */
export async function reencryptDocument(documentId: string, session: ReplacementSession, onProgress: (sent: number) => void = () => {}): Promise<void> {
	try {
		const { plain } = await openEvidence(documentId)
		await sendEncrypted(session.replacement.id, plain, session.recipients.map((recipient) => ({
			userId: recipient.user_id,
			publicKey: recipient.public_key,
			fingerprint: recipient.key_fingerprint,
		})), onProgress)
	} catch (error) {
		// L'accès est déjà retiré ; seule la nouvelle clé manque : la session est
		// abandonnée et la demande de rechiffrement reste à traiter.
		await deleteJson(`/documents/${encodeURIComponent(session.replacement.id)}/upload`).catch(() => null)
		throw new RekeyFailedError(error)
	}
}

/**
 * Révoque l'accès d'un compte à un document (ged-chiffree-6). En mode fort,
 * le document est aussitôt déchiffré dans le Worker, rechiffré avec une
 * nouvelle CEK pour les détenteurs restants et redéposé.
 *
 * @param documentId Identifiant du document.
 * @param userId Compte dont l'accès est retiré.
 * @param mode Forte ou douce.
 * @param onProgress Octets rechiffrés envoyés (révocation forte).
 */
export async function revokeAccess(documentId: string, userId: number, mode: RevocationMode, onProgress: (sent: number) => void = () => {}): Promise<void> {
	const result = (await postJson<{ data: StrongRevocation | { mode: 'soft' } }>(
		`/documents/${encodeURIComponent(documentId)}/revocations`,
		{ user_id: userId, mode },
	)).data
	if (result.mode === 'soft') {
		return
	}
	await reencryptDocument(documentId, result, onProgress)
}

/**
 * Rechiffrement échoué : l'accès reste retiré (révocation douce de fait) et
 * la demande de rechiffrement reste à traiter, relançable (ged-chiffree-9).
 */
export class RekeyFailedError extends Error {
	/**
	 * Construit l'erreur à partir de sa cause.
	 *
	 * @param cause Erreur du déchiffrement, du chiffrement ou de l'envoi.
	 */
	constructor(cause: unknown) {
		super('Rechiffrement inachevé', { cause })
	}
}
