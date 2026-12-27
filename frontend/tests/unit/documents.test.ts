/**
 * Dépôt d'une preuve chiffrée (ged-chiffree-3) : enchaînement des appels de la
 * session de téléversement (ouverture, parties pendant le chiffrement,
 * finalisation avec taille, hash et trousseau), abandon en cas d'échec, refus
 * sans clé d'équipe ; tailles lisibles. Écran Documents : dépôt ouvert à la
 * demande, un seul panneau à la fois sous la liste.
 */
import { createPinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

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
const { TEST_CONTEXT } = await import('../../src/api/testContext')
const { default: DocumentsView } = await import('../../src/views/DocumentsView.vue')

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

describe('écran Documents', () => {
	/** Document lisible de la liste. */
	const EVIDENCE = {
		id: 'DOC',
		test_id: 'TEST',
		name: 'preuve.png',
		mime: 'image/png',
		plain_size: 12,
		cipher_size: 300,
		cipher_hash: 'ab',
		schema_crypto: 'openpgp-v6/seipd2-aes256-gcm',
		status: 'ready',
		owner: 'Camille',
		links: [{ type: 'test', id: 'TEST' }],
		has_key: true,
		potentially_malicious: false,
		group_id: 'DOC',
		version: 1,
		superseded: false,
		keywords: ['scan'],
		comments_count: 0,
		created_at: '2026-12-15T10:00:00Z',
	}

	/** Réponses de l'API, par chemin sans paramètres. */
	const RESPONSES: Record<string, unknown> = {
		'/tests/TEST/documents': { data: [EVIDENCE], meta: { upload_policy: { max_file_size: 1024, allow_executables: false }, retention_until: null } },
		'/tests/TEST/share-requests': { data: [] },
		'/tests/TEST/vulnerabilities': { data: [], meta: { last_page: 1 } },
		'/tests/TEST/reencryptions': { data: [], meta: { progress: [] } },
		'/tests/TEST/sole-holder-documents': { data: [] },
		'/documents/DOC/access': { data: { granted: [], candidates: [{ user_id: 9, name: 'Dominique' }], owner_id: 1, holders: [{ user_id: 1, name: 'Camille' }] } },
		'/documents/DOC/comments': { data: [] },
		'/documents/DOC/versions': { data: [EVIDENCE] },
	}

	beforeEach(() => {
		vi.resetAllMocks()
		client.getJson.mockImplementation(async (path: string) => RESPONSES[path.split('?')[0] ?? ''])
	})

	/**
	 * Monte l'écran pour un chef de projet, une fois la liste chargée.
	 *
	 * @returns L'écran monté.
	 */
	async function mountView() {
		const wrapper = mount(DocumentsView, {
			props: { id: 'TEST' },
			global: {
				plugins: [i18n, createPinia()],
				provide: { [TEST_CONTEXT as symbol]: { test: ref({ id: 'TEST', phases: [], can_manage: true }), refresh: vi.fn(), pendingShares: ref(0), refreshShares: vi.fn() } },
			},
		})
		await flushPromises()

		return wrapper
	}

	it('ouvre le dépôt à la demande, et le referme par « Annuler »', async () => {
		const wrapper = await mountView()
		expect(wrapper.find('#document-fichier').exists()).toBe(false)

		await wrapper.get('button[aria-expanded="false"]').trigger('click')
		expect(wrapper.find('#document-fichier').exists()).toBe(true)

		await wrapper.get('.documents-upload .form-actions button[type="button"]').trigger('click')
		expect(wrapper.find('#document-fichier').exists()).toBe(false)
	})

	it('n’affiche qu’un panneau à la fois, et marque la ligne du document', async () => {
		const wrapper = await mountView()
		const row = wrapper.get('tbody tr')
		expect(row.attributes('aria-current')).toBeUndefined()

		await wrapper.get(`[aria-label="${fr.documents.details.openFor.replace('{name}', 'preuve.png')}"]`).trigger('click')
		await flushPromises()
		expect(wrapper.find('#details-titre').exists()).toBe(true)
		expect(row.attributes('aria-current')).toBe('true')

		await wrapper.get(`[aria-label="${fr.documents.shares.manageFor.replace('{name}', 'preuve.png')}"]`).trigger('click')
		await flushPromises()
		expect(wrapper.find('#details-titre').exists()).toBe(false)
		expect(wrapper.find('#acces-titre').exists()).toBe(true)
		// Le choix du compte n'apparaît qu'à la demande.
		expect(wrapper.find('#acces-compte').exists()).toBe(false)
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
