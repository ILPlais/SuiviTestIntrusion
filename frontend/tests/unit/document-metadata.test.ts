/**
 * Métadonnées et versions de la GED (ged-chiffree-8) : la recherche part dans
 * la requête de la liste, l'échéance de rétention est relue ; une nouvelle
 * version est chiffrée pour les détenteurs renvoyés par le serveur ; les
 * mots-clés et commentaires passent par leurs routes. Panneau de détails :
 * lecture d'abord, un seul formulaire à la fois, avec l'avertissement.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { EvidenceDocument } from '../../src/api/documents'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

const client = vi.hoisted(() => ({
	getJson: vi.fn(),
	postJson: vi.fn(),
	putJson: vi.fn(),
	postForm: vi.fn(),
	deleteJson: vi.fn(),
	API_BASE: '/api/v1',
}))
const crypto = vi.hoisted(() => ({ encryptEvidenceFile: vi.fn(), decryptEvidenceFile: vi.fn(), shareEvidenceKeysWith: vi.fn() }))

vi.mock('../../src/api/client', () => client)
vi.mock('../../src/crypto', () => crypto)

const documents = await import('../../src/api/documents')
const { default: DocumentDetails } = await import('../../src/components/DocumentDetails.vue')

describe('fetchDocumentList', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		client.getJson.mockResolvedValue({ data: [], meta: { upload_policy: { allow_executables: false }, retention_until: '2028-12-15T00:00:00Z' } })
	})

	it('ajoute la recherche à la requête et relit l’échéance de rétention', async () => {
		const list = await documents.fetchDocumentList('T1', '  rapport final ')

		expect(client.getJson).toHaveBeenCalledWith('/tests/T1/documents?search=rapport%20final')
		expect(list.retentionUntil).toBe('2028-12-15T00:00:00Z')
	})

	it('n’ajoute rien pour une recherche vide', async () => {
		await documents.fetchDocumentList('T1', '   ')

		expect(client.getJson).toHaveBeenCalledWith('/tests/T1/documents')
	})
})

describe('uploadVersion', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		client.postJson.mockImplementation(async (path: string) => ({
			data: path.endsWith('/versions')
				? { id: 'V2', version: 2, part_size: 16, recipients: [{ user_id: 3, public_key: 'clé 3', key_fingerprint: 'cc' }] }
				: { id: 'V2', version: 2, status: 'ready' },
		}))
		client.postForm.mockResolvedValue({ data: {} })
	})

	it('chiffre la nouvelle version pour les détenteurs de la version courante', async () => {
		crypto.encryptEvidenceFile.mockImplementation(async (_plain: Blob, recipients: unknown[], uploadPart: (part: Uint8Array, index: number) => Promise<void>) => {
			expect(recipients).toEqual([{ userId: 3, publicKey: 'clé 3', fingerprint: 'cc' }])
			await uploadPart(new Uint8Array(4), 0)
			return { cipherSize: 4, cipherHash: 'cd'.repeat(32), keyring: [{ userId: 3, pkesk: 'TkVX' }] }
		})

		const version = await documents.uploadVersion('V1', new File(['v2'], 'v2.png', { type: 'image/png' }), { type: 'image/png', executable: false }, false)

		expect(client.postJson.mock.calls[0]?.[0]).toBe('/documents/V1/versions')
		expect(client.postJson.mock.calls[0]?.[1]).toMatchObject({ name: 'v2.png', mime: 'image/png', plain_size: 2, executable: false })
		expect(client.postForm.mock.calls[0]?.[0]).toBe('/documents/V2/parts/0')
		expect(version.version).toBe(2)
	})
})

describe('mots-clés et commentaires', () => {
	beforeEach(() => {
		vi.resetAllMocks()
	})

	it('remplace la liste des mots-clés et renvoie celle enregistrée', async () => {
		client.putJson.mockResolvedValue({ data: { keywords: ['admin', 'scan'] } })

		expect(await documents.saveKeywords('D1', ['Admin', 'scan'])).toEqual(['admin', 'scan'])
		expect(client.putJson).toHaveBeenCalledWith('/documents/D1/keywords', { keywords: ['Admin', 'scan'] })
	})

	it('ajoute et retire un commentaire', async () => {
		client.postJson.mockResolvedValue({ data: { id: 'C1', body: 'Vu', author: 'Sam', can_delete: true, created_at: '2026-12-15T10:00:00Z' } })

		expect((await documents.addComment('D1', 'Vu')).id).toBe('C1')
		expect(client.postJson).toHaveBeenCalledWith('/documents/D1/comments', { body: 'Vu' })
		await documents.deleteComment('C1')
		expect(client.deleteJson).toHaveBeenCalledWith('/document-comments/C1')
	})
})

describe('DocumentDetails', () => {
	/** Version courante, avec un mot-clé enregistré. */
	const CURRENT = {
		id: 'D1',
		group_id: 'D1',
		name: 'preuve.png',
		version: 1,
		superseded: false,
		has_key: true,
		plain_size: 12,
		keywords: ['scan'],
		created_at: '2026-12-15T10:00:00Z',
	} as EvidenceDocument

	beforeEach(() => {
		vi.resetAllMocks()
		client.getJson.mockImplementation(async (path: string) => ({ data: path.endsWith('/versions') ? [CURRENT] : [] }))
	})

	/**
	 * Monte le panneau de détails, une fois commentaires et versions chargés.
	 *
	 * @returns Le panneau monté.
	 */
	async function mountDetails() {
		const wrapper = mount(DocumentDetails, {
			props: { testId: 'T1', document: CURRENT, policy: null },
			global: { plugins: [i18n] },
		})
		await flushPromises()

		return wrapper
	}

	it('se lit d’abord, puis ouvre un formulaire à la fois, avec l’avertissement', async () => {
		const wrapper = await mountDetails()
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.get('.keywords').text()).toBe('scan')

		// Ouvertures dans l'ordre du panneau : mots-clés, commentaire, version.
		await wrapper.findAll('.toolbar button')[0]!.trigger('click')
		expect((wrapper.get('#details-mots-cles').element as HTMLInputElement).value).toBe('scan')
		expect(wrapper.get('.warn').text()).toBe(fr.documents.details.clearWarning)

		// Le bouton des mots-clés est masqué : celui du commentaire est le premier.
		await wrapper.findAll('.toolbar button')[0]!.trigger('click')
		expect(wrapper.find('#details-mots-cles').exists()).toBe(false)
		expect(wrapper.find('#details-commentaire').exists()).toBe(true)
		expect(wrapper.get('.warn').text()).toBe(fr.documents.details.clearWarning)
	})

	it('revient à la lecture, avec les mots-clés enregistrés', async () => {
		client.putJson.mockResolvedValue({ data: { keywords: ['admin', 'scan'] } })
		const wrapper = await mountDetails()
		await wrapper.findAll('.toolbar button')[0]!.trigger('click')
		await wrapper.get('#details-mots-cles').setValue('Admin, scan')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(client.putJson).toHaveBeenCalledWith('/documents/D1/keywords', { keywords: ['Admin', 'scan'] })
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.findAll('.keywords .tag').map((tag) => tag.text())).toEqual(['admin', 'scan'])
		expect(wrapper.get('[role="status"]').text()).toBe(fr.common.saved)
	})
})
