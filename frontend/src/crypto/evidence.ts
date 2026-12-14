/**
 * Chiffrement des preuves de la GED (ged-chiffree-3, 13.01, 13.05), importé par
 * le seul Worker crypto (13.04) : la CEK naît, sert et disparaît ici.
 *
 * - CEK : 32 octets aléatoires, session key AES-256 d'OpenPGP ;
 * - blob : un seul paquet SEIPD v2 (AES-256-GCM, blocs de 256 Kio), sans
 *   destinataire, produit en flux et livré par parties d'environ 16 Mio, ce
 *   qui borne la mémoire quelle que soit la taille du fichier (preuve de
 *   faisabilité de 13.01) ;
 * - hash SHA-256 du ciphertext, calculé au fil des parties : le serveur le
 *   vérifie à la réception, le téléchargement aussi (ged-chiffree-4) ;
 * - trousseau d'équipe : un PKESK v6 détaché par membre (13.05), après
 *   contrôle de l'empreinte de chaque clé publique reçue du serveur.
 */
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import * as openpgp from 'openpgp'
import { SCHEMA_CRYPTO } from './protocol'

// Valeur de `schema_crypto` des documents produits ici (13.01), déclarée dans le
// protocole pour que le fil principal la lise sans charger openpgp.
export { SCHEMA_CRYPTO }

/** Taille visée d'une partie envoyée (16 Mio). */
export const PART_SIZE = 16 * 1024 * 1024

/** Configuration openpgp.js de 13.01 : SEIPD v2, AES-256-GCM, blocs de 2^18 octets. */
const CONFIG: Partial<openpgp.Config> = {
	aeadProtect: true,
	preferredAEADAlgorithm: openpgp.enums.aead.gcm,
	aeadChunkSizeByte: 12,
}

/** Membre de l'équipe pour qui la CEK est chiffrée, tel que l'API le publie (engagement-9). */
export interface Recipient {
	userId: number
	/** Clé publique OpenPGP armurée. */
	publicKey: string
	/** Empreinte v6 annoncée par le serveur. */
	fingerprint: string
}

/** Entrée de trousseau : un PKESK v6 détaché, en Base64. */
export interface KeyringEntry {
	userId: number
	pkesk: string
}

/** Résultat du chiffrement d'une preuve, à envoyer avec le blob. */
export interface EncryptedEvidence {
	schema: string
	plainSize: number
	cipherSize: number
	/** SHA-256 du blob, en hexadécimal. */
	cipherHash: string
	keyring: KeyringEntry[]
}

/** Erreur du chiffrement d'une preuve. */
export class EvidenceError extends Error {
	readonly reason: 'fingerprint_mismatch' | 'no_recipient' | 'unsupported' | 'integrity' | 'no_key'

	/**
	 * Construit l'erreur avec son motif.
	 *
	 * @param reason Motif de l'échec.
	 */
	constructor(reason: EvidenceError['reason']) {
		super(`Preuve chiffrée : ${reason}`)
		this.reason = reason
	}
}

/**
 * Lit les clés publiques de l'équipe et vérifie que chacune a bien l'empreinte
 * annoncée : un serveur qui substituerait une clé serait détecté ici, et la
 * vérification hors bande des empreintes (11.11) porte sur ces mêmes valeurs.
 *
 * @param recipients Membres de l'équipe.
 * @returns Les clés lues, dans l'ordre reçu.
 */
async function readRecipients(recipients: Recipient[]): Promise<{ userId: number, key: openpgp.Key }[]> {
	if (recipients.length === 0) {
		throw new EvidenceError('no_recipient')
	}

	return Promise.all(recipients.map(async ({ userId, publicKey, fingerprint }) => {
		const key = await openpgp.readKey({ armoredKey: publicKey })
		if (key.getFingerprint().toLowerCase() !== fingerprint.toLowerCase()) {
			throw new EvidenceError('fingerprint_mismatch')
		}

		return { userId, key }
	}))
}

/**
 * Décode du Base64 en octets.
 *
 * @param text Chaîne Base64.
 * @returns Les octets.
 */
function fromBase64(text: string): Uint8Array {
	const binary = atob(text)
	const bytes = new Uint8Array(binary.length)
	for (let index = 0; index < binary.length; index++) {
		bytes[index] = binary.charCodeAt(index)
	}

	return bytes
}

/**
 * Encode des octets en Base64.
 *
 * @param bytes Octets.
 * @returns La chaîne Base64.
 */
function toBase64(bytes: Uint8Array): string {
	let binary = ''
	for (const byte of bytes) {
		binary += String.fromCharCode(byte)
	}

	return btoa(binary)
}

/**
 * Chiffre la CEK pour chaque membre : un PKESK v6 détaché chacun.
 *
 * @param cek Clé de contenu.
 * @param members Clés vérifiées de l'équipe.
 * @returns Les entrées de trousseau.
 */
async function buildKeyring(cek: Uint8Array, members: { userId: number, key: openpgp.Key }[]): Promise<KeyringEntry[]> {
	return Promise.all(members.map(async ({ userId, key }) => ({
		userId,
		pkesk: toBase64(await openpgp.encryptSessionKey({
			data: cek,
			algorithm: 'aes256',
			aeadAlgorithm: 'gcm',
			encryptionKeys: key,
			format: 'binary',
		})),
	})))
}

/**
 * Chiffre une preuve en flux pour l'équipe du test.
 *
 * @param plain Flux du clair (`File.stream()`).
 * @param recipients Membres de l'équipe, clés publiques et empreintes.
 * @param onPart Reçoit chaque partie du blob, dans l'ordre ; la lecture attend
 *   sa promesse (contre-pression : une partie envoyée avant la suivante).
 * @param partSize Taille visée d'une partie, en octets.
 * @returns Tailles, hash du blob et trousseau d'équipe.
 */
export async function encryptEvidence(
	plain: ReadableStream<Uint8Array>,
	recipients: Recipient[],
	onPart: (part: Uint8Array) => Promise<void>,
	partSize: number = PART_SIZE,
): Promise<EncryptedEvidence> {
	const members = await readRecipients(recipients)
	const cek = crypto.getRandomValues(new Uint8Array(32))
	try {
		let plainSize = 0
		const counted = plain.pipeThrough(new TransformStream<Uint8Array, Uint8Array>({
			transform(chunk, controller) {
				plainSize += chunk.length
				controller.enqueue(chunk)
			},
		}))
		const encrypted = await openpgp.encrypt({
			message: await openpgp.createMessage({ binary: counted, format: 'binary' }),
			sessionKey: { data: cek, algorithm: 'aes256', aeadAlgorithm: 'gcm' },
			format: 'binary',
			config: CONFIG,
		}) as ReadableStream<Uint8Array>

		const hash = sha256.create()
		let cipherSize = 0
		let pending: Uint8Array[] = []
		let pendingSize = 0
		/** Assemble et livre la partie en attente. */
		const flush = async (): Promise<void> => {
			const part = new Uint8Array(pendingSize)
			let offset = 0
			for (const chunk of pending) {
				part.set(chunk, offset)
				offset += chunk.length
			}
			pending = []
			pendingSize = 0
			await onPart(part)
		}

		const reader = encrypted.getReader()
		for (;;) {
			const { done, value } = await reader.read()
			if (done) {
				break
			}
			hash.update(value)
			cipherSize += value.length
			pending.push(value)
			pendingSize += value.length
			if (pendingSize >= partSize) {
				await flush()
			}
		}
		if (pendingSize > 0) {
			await flush()
		}

		return {
			schema: SCHEMA_CRYPTO,
			plainSize,
			cipherSize,
			cipherHash: bytesToHex(hash.digest()),
			keyring: await buildKeyring(cek, members),
		}
	} finally {
		// La CEK ne survit pas à l'opération (13.04) : seules les entrées chiffrées sortent.
		cek.fill(0)
	}
}

/**
 * Tire la CEK d'une entrée de trousseau avec la clé privée.
 *
 * @param pkesk PKESK v6 en Base64.
 * @param privateKey Clé privée déverrouillée.
 * @returns La CEK (à effacer après usage).
 */
async function openCek(pkesk: string, privateKey: openpgp.PrivateKey): Promise<Uint8Array> {
	try {
		const [sessionKey] = await openpgp.decryptSessionKeys({
			message: await openpgp.readMessage({ binaryMessage: fromBase64(pkesk) }),
			decryptionKeys: privateKey,
		})
		if (!sessionKey) {
			throw new EvidenceError('no_key')
		}

		return sessionKey.data
	} catch {
		throw new EvidenceError('no_key')
	}
}

/** Document dont un détenteur partage la CEK (ged-chiffree-5). */
export interface EvidenceToShare {
	/** Identifiant du document. */
	id: string
	/** Valeur de `schema_crypto`. */
	schema: string
	/** Entrée de trousseau du détenteur : PKESK v6 en Base64. */
	pkesk: string
}

/** Entrée de trousseau produite pour le bénéficiaire d'un partage. */
export interface SharedEntry {
	/** Identifiant du document. */
	documentId: string
	/** PKESK v6 pour le bénéficiaire, en Base64. */
	pkesk: string
}

/**
 * Partage des CEK avec un bénéficiaire (ged-chiffree-5, 11.11) : chaque CEK est
 * tirée de l'entrée du détenteur puis chiffrée pour la clé publique du
 * bénéficiaire, dont l'empreinte est vérifiée d'abord (celle que le
 * détenteur a contrôlée hors bande). Les blobs ne sont pas touchés.
 *
 * @param documents Documents à partager, avec l'entrée du détenteur.
 * @param beneficiary Clé publique et empreinte du bénéficiaire.
 * @param privateKey Clé privée déverrouillée du détenteur.
 * @returns Une entrée de trousseau par document.
 */
export async function shareEvidenceKeys(
	documents: EvidenceToShare[],
	beneficiary: Recipient,
	privateKey: openpgp.PrivateKey,
): Promise<SharedEntry[]> {
	const [{ key }] = await readRecipients([beneficiary])
	const entries: SharedEntry[] = []
	for (const document of documents) {
		if (document.schema !== SCHEMA_CRYPTO) {
			throw new EvidenceError('unsupported')
		}
		const cek = await openCek(document.pkesk, privateKey)
		try {
			const [entry] = await buildKeyring(cek, [{ userId: beneficiary.userId, key }])
			entries.push({ documentId: document.id, pkesk: entry.pkesk })
		} finally {
			cek.fill(0)
		}
	}

	return entries
}

/** Ce que le serveur annonce d'un document à déchiffrer (ged-chiffree-4). */
export interface EvidenceToDecrypt {
	/** Valeur de `schema_crypto` : seule celle de la V1 est connue. */
	schema: string
	/** SHA-256 attendu du blob, en hexadécimal. */
	cipherHash: string
	/** Entrée de trousseau de l'utilisateur : PKESK v6 en Base64. */
	pkesk: string
}

/**
 * Déchiffre une preuve (ged-chiffree-4, 13.01) : CEK tirée du PKESK avec la clé
 * privée, puis blob déchiffré en flux pendant que son SHA-256 est calculé.
 * Aucun clair n'est livré si le hash diffère de celui enregistré à la
 * finalisation, ou si un tag AEAD échoue (blob altéré ou tronqué).
 *
 * Le clair est rassemblé en mémoire : la taille d'un dépôt est plafonnée
 * (`GED_MAX_FILE_SIZE`, 100 Mio par défaut), voir la preuve de faisabilité
 * de 13.01 pour la mémoire consommée.
 *
 * @param blob Flux du blob chiffré, tel que servi par l'API.
 * @param expected Schéma, hash et entrée de trousseau annoncés.
 * @param privateKey Clé privée déverrouillée de l'utilisateur.
 * @returns Les morceaux du clair, dans l'ordre.
 */
export async function decryptEvidence(
	blob: ReadableStream<Uint8Array>,
	expected: EvidenceToDecrypt,
	privateKey: openpgp.PrivateKey,
): Promise<Uint8Array[]> {
	if (expected.schema !== SCHEMA_CRYPTO) {
		throw new EvidenceError('unsupported')
	}

	const cek = await openCek(expected.pkesk, privateKey)
	const hash = sha256.create()
	const hashed = blob.pipeThrough(new TransformStream<Uint8Array, Uint8Array>({
		transform(chunk, controller) {
			hash.update(chunk)
			controller.enqueue(chunk)
		},
	}))
	const chunks: Uint8Array[] = []
	try {
		// Un PKESK v6 ne porte pas l'algorithme : il vient de schema_crypto (13.01).
		const { data } = await openpgp.decrypt({
			message: await openpgp.readMessage({ binaryMessage: hashed }),
			sessionKeys: { data: cek, algorithm: 'aes256', aeadAlgorithm: 'gcm' },
			format: 'binary',
			config: { allowUnauthenticatedStream: false },
		})
		const reader = (data as ReadableStream<Uint8Array>).getReader()
		for (;;) {
			const { done, value } = await reader.read()
			if (done) {
				break
			}
			chunks.push(value)
		}
	} catch {
		throw new EvidenceError('integrity')
	} finally {
		cek.fill(0)
	}

	if (bytesToHex(hash.digest()) !== expected.cipherHash.toLowerCase()) {
		throw new EvidenceError('integrity')
	}

	return chunks
}
