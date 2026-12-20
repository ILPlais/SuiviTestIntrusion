/**
 * Secret d'un compte de test (engagement-7, 13.01) : chiffré dans le navigateur
 * et déposé dans la GED, lié au compte ; remplacé par une nouvelle version ;
 * affiché seulement à la demande, après déchiffrement, puis masqué.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { NoTeamKeyError, openEvidence, uploadEvidence, uploadVersion, type EvidenceDocument, type EvidenceDocumentDetail } from '../../src/api/documents'
import type { ScopeObject } from '../../src/api/scope'
import AccountSecret from '../../src/components/AccountSecret.vue'
import { i18n } from '../../src/i18n'

vi.mock('../../src/api/documents', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/documents')>(),
	uploadEvidence: vi.fn(),
	uploadVersion: vi.fn(),
	openEvidence: vi.fn(),
}))

/** Compte de test du périmètre. */
const ACCOUNT: ScopeObject = {
	id: 'A1',
	test_id: 'T',
	type: 'account',
	label: 'admin',
	parent_id: null,
	included: true,
	comment: null,
	constraints: null,
	created_at: '2026-12-20T08:00:00Z',
	updated_at: '2026-12-20T08:00:00Z',
	can_manage: true,
	account: { username: 'admin', role_description: 'Administrateur' },
}

/** Secret déjà déposé pour le compte. */
const SECRET = { id: 'D1', name: 'secret-admin.txt', mime: 'text/plain', links: [{ type: 'scope_object', id: 'A1' }] } as unknown as EvidenceDocument

/**
 * Monte le composant.
 *
 * @param secret Secret déjà déposé, ou null.
 * @param canWrite Vrai pour un membre de l'équipe du test.
 * @returns Le composant monté.
 */
function mountSecret(secret: EvidenceDocument | null, canWrite = true) {
	return mount(AccountSecret, {
		props: { testId: 'T', account: ACCOUNT, secret, canWrite },
		global: { plugins: [i18n] },
	})
}

beforeEach(() => {
	vi.mocked(uploadEvidence).mockReset()
	vi.mocked(uploadVersion).mockReset()
	vi.mocked(openEvidence).mockReset()
})

describe('AccountSecret', () => {
	it('chiffre la saisie et la dépose dans la GED, liée au compte', async () => {
		vi.mocked(uploadEvidence).mockResolvedValue(SECRET)
		const wrapper = mountSecret(null)

		await wrapper.get('button[aria-expanded]').trigger('click')
		await wrapper.get('input[type="password"]').setValue('S3cr3t!')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		const [testId, file, links, check, confirm] = vi.mocked(uploadEvidence).mock.calls[0] ?? []
		expect(testId).toBe('T')
		expect(file?.type).toBe('text/plain')
		expect(await file?.text()).toBe('S3cr3t!')
		expect(links).toEqual([{ type: 'scope_object', id: 'A1' }])
		expect(check).toEqual({ type: 'text/plain', executable: false })
		expect(confirm).toBe(false)
		expect(wrapper.emitted('saved')).toHaveLength(1)
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.get('[role="status"]').text()).toBe(i18n.global.t('secrets.saved'))
	})

	it('remplace un secret existant par une nouvelle version du même document', async () => {
		vi.mocked(uploadVersion).mockResolvedValue(SECRET)
		const wrapper = mountSecret(SECRET)

		await wrapper.get('button[aria-expanded]').trigger('click')
		await wrapper.get('input[type="password"]').setValue('N0uveau')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(uploadEvidence).not.toHaveBeenCalled()
		expect(vi.mocked(uploadVersion).mock.calls[0]?.[0]).toBe('D1')
		expect(await vi.mocked(uploadVersion).mock.calls[0]?.[1].text()).toBe('N0uveau')
	})

	it('déchiffre le secret à la demande, puis le masque', async () => {
		vi.mocked(openEvidence).mockResolvedValue({ document: SECRET as unknown as EvidenceDocumentDetail, plain: new Blob(['S3cr3t!']) })
		const wrapper = mountSecret(SECRET, false)

		expect(wrapper.find('code').exists()).toBe(false)
		expect(wrapper.find('button[aria-expanded]').exists()).toBe(false)
		await wrapper.get('button[aria-pressed]').trigger('click')
		await flushPromises()

		expect(openEvidence).toHaveBeenCalledWith('D1')
		expect(wrapper.get('code').text()).toBe('S3cr3t!')
		await wrapper.get('button[aria-pressed]').trigger('click')
		expect(wrapper.find('code').exists()).toBe(false)
	})

	it('explique un dépôt impossible faute de clé dans l\'équipe', async () => {
		vi.mocked(uploadEvidence).mockRejectedValue(new NoTeamKeyError())
		const wrapper = mountSecret(null)

		await wrapper.get('button[aria-expanded]').trigger('click')
		await wrapper.get('input[type="password"]').setValue('S3cr3t!')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(wrapper.get('[role="alert"]').text()).toBe(i18n.global.t('documents.noTeamKey'))
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('n\'offre rien à un lecteur quand aucun secret n\'est déposé', () => {
		const wrapper = mountSecret(null, false)

		expect(wrapper.findAll('button')).toHaveLength(0)
		expect(wrapper.text()).toBe(i18n.global.t('secrets.none'))
	})
})
