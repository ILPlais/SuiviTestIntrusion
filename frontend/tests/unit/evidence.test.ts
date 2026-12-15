// @vitest-environment node
// (openpgp.js vérifie ses tableaux d'octets avec instanceof : pas de contexte jsdom ici.)
/**
 * Chiffrement d'une preuve (ged-chiffree-3, 13.01, 13.05) : CEK aléatoire,
 * blob SEIPD v2 découpé en parties, hash SHA-256 du ciphertext, trousseau
 * d'équipe (un PKESK v6 par membre), empreintes vérifiées ; déchiffrement
 * (ged-chiffree-4) avec contrôle du hash et des tags AEAD ; partage de la CEK
 * à un bénéficiaire (ged-chiffree-5).
 */
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import * as openpgp from 'openpgp'
import { beforeAll, describe, expect, it } from 'vitest'
import { decryptEvidence, encryptEvidence, EvidenceError, SCHEMA_CRYPTO, shareEvidenceKeys, type Recipient } from '../../src/crypto/evidence'

/** Membre de test : clé privée et destinataire publié par le serveur. */
interface Member {
	privateKey: openpgp.PrivateKey
	recipient: Recipient
}

/**
 * Crée un membre avec une clé v6 Ed25519 / X25519.
 *
 * @param userId Identifiant du compte.
 * @returns Le membre.
 */
async function member(userId: number): Promise<Member> {
	const { privateKey, publicKey } = await openpgp.generateKey({
		type: 'curve25519',
		userIDs: [{ name: `membre-${userId}` }],
		format: 'object',
		config: { v6Keys: true },
	})

	return { privateKey, recipient: { userId, publicKey: publicKey.armor(), fingerprint: publicKey.getFingerprint() } }
}

/**
 * Flux d'octets à partir d'un tableau, découpé en morceaux irréguliers.
 *
 * @param data Octets à lire.
 * @returns Le flux.
 */
function streamOf(data: Uint8Array): ReadableStream<Uint8Array> {
	let offset = 0

	return new ReadableStream({
		pull(controller) {
			if (offset >= data.length) {
				controller.close()

				return
			}
			const size = 1000 + (offset % 7) * 333
			controller.enqueue(data.slice(offset, offset + size))
			offset += size
		},
	})
}

/**
 * Concatène des parties.
 *
 * @param parts Parties dans l'ordre.
 * @returns Les octets assemblés.
 */
function concat(parts: Uint8Array[]): Uint8Array {
	const whole = new Uint8Array(parts.reduce((total, part) => total + part.length, 0))
	let offset = 0
	for (const part of parts) {
		whole.set(part, offset)
		offset += part.length
	}

	return whole
}

/**
 * Déchiffre un blob avec l'entrée de trousseau d'un membre.
 *
 * @param blob Blob SEIPD v2.
 * @param entry Entrée PKESK en Base64.
 * @param privateKey Clé privée du membre.
 * @returns Le clair.
 */
async function open(blob: Uint8Array, entry: string, privateKey: openpgp.PrivateKey): Promise<Uint8Array> {
	const [sessionKey] = await openpgp.decryptSessionKeys({
		message: await openpgp.readMessage({ binaryMessage: Uint8Array.from(atob(entry), (c) => c.charCodeAt(0)) }),
		decryptionKeys: privateKey,
	})
	const { data } = await openpgp.decrypt({
		message: await openpgp.readMessage({ binaryMessage: blob }),
		sessionKeys: { data: sessionKey.data, algorithm: 'aes256' },
		format: 'binary',
	})

	return data
}

describe('encryptEvidence', () => {
	let author: Member
	let manager: Member
	let tester: Member
	let client: Member
	const plain = new Uint8Array(200_000)

	beforeAll(async () => {
		[author, manager, tester, client] = await Promise.all([member(1), member(2), member(3), member(4)])
		for (let i = 0; i < plain.length; i++) {
			plain[i] = (i * 31) % 251
		}
	})

	it('chiffre en parties un blob SEIPD v2 sans destinataire, lisible par chaque membre de l\'équipe', async () => {
		const parts: Uint8Array[] = []
		const result = await encryptEvidence(streamOf(plain), [author.recipient, manager.recipient, tester.recipient], async (part) => {
			parts.push(part)
		}, 50_000)
		const blob = concat(parts)

		expect(result.schema).toBe(SCHEMA_CRYPTO)
		expect(result.plainSize).toBe(plain.length)
		expect(result.cipherSize).toBe(blob.length)
		expect(result.cipherHash).toBe(bytesToHex(sha256(blob)))
		expect(parts.length).toBeGreaterThan(1)
		expect(parts.slice(0, -1).every((part) => part.length >= 50_000)).toBe(true)

		// Le blob ne porte qu'un paquet SEIPD v2 : aucun destinataire (13.01).
		const message = await openpgp.readMessage({ binaryMessage: blob })
		expect(message.packets.map((packet) => packet.constructor.name)).toEqual(['SymEncryptedIntegrityProtectedDataPacket'])

		expect(result.keyring.map((entry) => entry.userId)).toEqual([1, 2, 3])
		for (const [index, who] of [author, manager, tester].entries()) {
			expect(await open(blob, result.keyring[index].pkesk, who.privateKey)).toEqual(plain)
		}
	})

	it('n\'ouvre rien à un compte hors du trousseau (client final)', async () => {
		const parts: Uint8Array[] = []
		const result = await encryptEvidence(streamOf(plain), [author.recipient], async (part) => {
			parts.push(part)
		})

		await expect(open(concat(parts), result.keyring[0].pkesk, client.privateKey)).rejects.toThrow()
	})

	it('refuse une clé publique dont l\'empreinte ne correspond pas à celle annoncée', async () => {
		const forged: Recipient = { ...tester.recipient, fingerprint: author.recipient.fingerprint }
		const promise = encryptEvidence(streamOf(plain), [author.recipient, forged], async () => {})

		await expect(promise).rejects.toBeInstanceOf(EvidenceError)
		await expect(promise).rejects.toMatchObject({ reason: 'fingerprint_mismatch' })
	})

	it('refuse une équipe vide', async () => {
		await expect(encryptEvidence(streamOf(plain), [], async () => {})).rejects.toMatchObject({ reason: 'no_recipient' })
	})
})

describe('decryptEvidence', () => {
	let tester: Member
	let client: Member
	const plain = new Uint8Array(600_000)
	let blob: Uint8Array
	let result: Awaited<ReturnType<typeof encryptEvidence>>

	beforeAll(async () => {
		[tester, client] = await Promise.all([member(3), member(4)])
		for (let i = 0; i < plain.length; i++) {
			plain[i] = (i * 17) % 253
		}
		const parts: Uint8Array[] = []
		result = await encryptEvidence(streamOf(plain), [tester.recipient], async (part) => {
			parts.push(part)
		})
		blob = concat(parts)
	})

	/**
	 * Attentes du serveur pour le blob chiffré du test.
	 *
	 * @returns Schéma, hash et entrée du testeur.
	 */
	function expected() {
		return { schema: SCHEMA_CRYPTO, cipherHash: result.cipherHash, pkesk: result.keyring[0].pkesk }
	}

	it('rend le clair intact d\'un blob dont le hash correspond', async () => {
		const chunks = await decryptEvidence(streamOf(blob), expected(), tester.privateKey)

		expect(concat(chunks)).toEqual(plain)
	})

	it('ne livre rien si le hash enregistré diffère', async () => {
		await expect(decryptEvidence(streamOf(blob), { ...expected(), cipherHash: '0'.repeat(64) }, tester.privateKey))
			.rejects.toMatchObject({ reason: 'integrity' })
	})

	it('ne livre rien pour un blob altéré ou tronqué', async () => {
		const altered = blob.slice()
		altered[altered.length - 100] ^= 1
		await expect(decryptEvidence(streamOf(altered), expected(), tester.privateKey)).rejects.toMatchObject({ reason: 'integrity' })
		await expect(decryptEvidence(streamOf(blob.slice(0, blob.length - 5000)), expected(), tester.privateKey)).rejects.toMatchObject({ reason: 'integrity' })
	})

	it('refuse une clé hors du trousseau et un schéma inconnu', async () => {
		await expect(decryptEvidence(streamOf(blob), expected(), client.privateKey)).rejects.toMatchObject({ reason: 'no_key' })
		await expect(decryptEvidence(streamOf(blob), { ...expected(), schema: 'openpgp-v7' }, tester.privateKey)).rejects.toBeInstanceOf(EvidenceError)
	})
})

describe('shareEvidenceKeys', () => {
	let holder: Member
	let beneficiary: Member
	const plain = new TextEncoder().encode('uid=0(root) gid=0(root)')
	let blob: Uint8Array
	let result: Awaited<ReturnType<typeof encryptEvidence>>

	beforeAll(async () => {
		[holder, beneficiary] = await Promise.all([member(5), member(6)])
		const parts: Uint8Array[] = []
		result = await encryptEvidence(streamOf(plain), [holder.recipient], async (part) => {
			parts.push(part)
		})
		blob = concat(parts)
	})

	it('rend au bénéficiaire une entrée qui déchiffre le blob, sans toucher au blob', async () => {
		const [entry] = await shareEvidenceKeys(
			[{ id: 'doc-1', schema: SCHEMA_CRYPTO, pkesk: result.keyring[0].pkesk }],
			beneficiary.recipient,
			holder.privateKey,
		)

		expect(entry.documentId).toBe('doc-1')
		const chunks = await decryptEvidence(streamOf(blob), { schema: SCHEMA_CRYPTO, cipherHash: result.cipherHash, pkesk: entry.pkesk }, beneficiary.privateKey)
		expect(concat(chunks)).toEqual(plain)
	})

	it('refuse une clé dont l\'empreinte diffère de celle vérifiée', async () => {
		const forged: Recipient = { ...beneficiary.recipient, fingerprint: holder.recipient.fingerprint }

		await expect(shareEvidenceKeys([{ id: 'doc-1', schema: SCHEMA_CRYPTO, pkesk: result.keyring[0].pkesk }], forged, holder.privateKey))
			.rejects.toMatchObject({ reason: 'fingerprint_mismatch' })
	})

	it('refuse un détenteur qui n\'a pas la clé du document', async () => {
		await expect(shareEvidenceKeys([{ id: 'doc-1', schema: SCHEMA_CRYPTO, pkesk: result.keyring[0].pkesk }], holder.recipient, beneficiary.privateKey))
			.rejects.toMatchObject({ reason: 'no_key' })
	})
})
