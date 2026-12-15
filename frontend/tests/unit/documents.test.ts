/**
 * Dépôt d'une preuve chiffrée (ged-chiffree-3) : enchaînement des appels de la
 * session de téléversement (ouverture, parties pendant le chiffrement,
 * finalisation avec taille, hash et trousseau), abandon en cas d'échec, refus
 * sans clé d'équipe ; tailles lisibles.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const client = vi.hoisted(() => ({
	getJson: vi.fn(),
	postJson: vi.fn(),
	postForm: vi.fn(),
	deleteJson: vi.fn(),
}))
const crypto = vi.hoisted(() => ({ encryptEvidenceFile: vi.fn() }))
const members = vi.hoisted(() => ({ fetchMembers: vi.fn() }))

vi.mock('../../src/api/client', () => client)
vi.mock('../../src/crypto', () => crypto)
vi.mock('../../src/api/testMembers', () => members)

const { NoTeamKeyError, uploadEvidence } = await import('../../src/api/documents')
const { formatSize } = await import('../../src/utils/sizes')

/** Équipe : un membre avec clé, un sans coffre (ignoré). */
const TEAM = [
	{ user_id: 1, name: 'Camille', role: 'project_manager', public_key: 'clé 1', key_fingerprint: 'aa' },
	{ user_id: 2, name: 'Sam', role: 'tester', public_key: null, key_fingerprint: null },
]

describe('uploadEvidence', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		members.fetchMembers.mockResolvedValue(TEAM)
		client.postJson.mockImplementation(async (path: string) => ({
			data: path.endsWith('/complete') ? { id: 'DOC', name: 'preuve.png', status: 'ready' } : { id: 'DOC', status: 'uploading' },
		}))
		client.postForm.mockResolvedValue({ data: {} })
		client.deleteJson.mockResolvedValue(null)
	})

	it('ouvre la session, envoie les parties puis finalise avec taille, hash et trousseau', async () => {
		crypto.encryptEvidenceFile.mockImplementation(async (_file: Blob, recipients: unknown[], uploadPart: (part: Uint8Array, index: number) => Promise<void>) => {
			expect(recipients).toEqual([{ userId: 1, publicKey: 'clé 1', fingerprint: 'aa' }])
			await uploadPart(new Uint8Array(10), 0)
			await uploadPart(new Uint8Array(5), 1)
			return { schema: 'openpgp-v6/seipd2-aes256-gcm', plainSize: 12, cipherSize: 15, cipherHash: 'ab'.repeat(32), keyring: [{ userId: 1, pkesk: 'UEtFU0s=' }] }
		})
		const progress: number[] = []
		const file = new File([new Uint8Array(12)], 'preuve.png', { type: 'image/png' })

		const document = await uploadEvidence('TEST', file, [{ type: 'test', id: 'TEST' }], { type: 'image/png', executable: false }, false, (sent) => progress.push(sent))

		expect(document.status).toBe('ready')
		expect(client.postJson).toHaveBeenNthCalledWith(1, '/tests/TEST/documents', {
			name: 'preuve.png',
			mime: 'image/png',
			plain_size: 12,
			executable: false,
			confirm_malicious: false,
			schema_crypto: 'openpgp-v6/seipd2-aes256-gcm',
			links: [{ type: 'test', id: 'TEST' }],
		})
		expect(client.postForm.mock.calls.map((call) => call[0])).toEqual(['/documents/DOC/parts/0', '/documents/DOC/parts/1'])
		expect(progress).toEqual([10, 15])
		expect(client.postJson).toHaveBeenNthCalledWith(2, '/documents/DOC/complete', {
			cipher_size: 15,
			cipher_hash: 'ab'.repeat(32),
			keyring: [{ user_id: 1, pkesk: 'UEtFU0s=' }],
		})
		expect(client.deleteJson).not.toHaveBeenCalled()
	})

	it('abandonne la session si une partie échoue', async () => {
		client.postForm.mockRejectedValue(new Error('réseau'))
		crypto.encryptEvidenceFile.mockImplementation(async (_file: Blob, _recipients: unknown[], uploadPart: (part: Uint8Array, index: number) => Promise<void>) => {
			await uploadPart(new Uint8Array(1), 0)
		})

		await expect(uploadEvidence('TEST', new File(['x'], 'x.txt'), [{ type: 'test', id: 'TEST' }], { type: 'text/plain', executable: false }, false)).rejects.toThrow('réseau')
		expect(client.deleteJson).toHaveBeenCalledWith('/documents/DOC/upload')
	})

	it('refuse sans membre doté d’une clé, avant toute ouverture', async () => {
		members.fetchMembers.mockResolvedValue([TEAM[1]])

		await expect(uploadEvidence('TEST', new File(['x'], 'x.txt'), [], { type: 'text/plain', executable: false }, false)).rejects.toBeInstanceOf(NoTeamKeyError)
		expect(client.postJson).not.toHaveBeenCalled()
	})
})

describe('formatSize', () => {
	it('emploie les unités binaires avec une décimale au plus', () => {
		expect(formatSize(512, 'fr')).toBe('512 o')
		expect(formatSize(412 * 1024, 'fr')).toBe('412 Kio')
		expect(formatSize(38.2 * 1024 * 1024, 'fr')).toBe('38,2 Mio')
		expect(formatSize(1024 ** 3, 'fr')).toBe('1 Gio')
	})
})
