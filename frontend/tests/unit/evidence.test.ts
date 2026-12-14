// @vitest-environment node
// (openpgp.js vérifie ses tableaux d'octets avec instanceof : pas de contexte jsdom ici.)
/**
 * Chiffrement d'une preuve (ged-chiffree-3, 13.01, 13.05) : CEK aléatoire,
 * blob SEIPD v2 découpé en parties, hash SHA-256 du ciphertext, trousseau
 * d'équipe (un PKESK v6 par membre), empreintes vérifiées.
 */
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import * as openpgp from 'openpgp'
import { beforeAll, describe, expect, it } from 'vitest'
import { encryptEvidence, EvidenceError, SCHEMA_CRYPTO, type Recipient } from '../../src/crypto/evidence'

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
