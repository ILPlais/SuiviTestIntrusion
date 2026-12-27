/**
 * Secret d'un compte de test (engagement-7, 13.01) : enveloppé à taille fixe,
 * chiffré dans le navigateur et déposé dans la GED, lié au compte ; remplacé
 * par une nouvelle version, y compris quand un collègue l'a déposé entre-temps ;
 * affiché seulement à la demande, puis oublié au masquage, au verrouillage du
 * coffre et au changement de version.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia, type Pinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../src/api/client'
import {
	fetchDocuments,
	NoTeamKeyError,
	openEvidence,
	uploadEvidence,
	uploadVersion,
	type EvidenceDocument,
	type EvidenceDocumentDetail,
} from '../../src/api/documents'
import type { ScopeObject } from '../../src/api/scope'
import AccountSecret from '../../src/components/AccountSecret.vue'
import { i18n } from '../../src/i18n'
import { useAuthStore } from '../../src/stores/auth'
import { decodeSecret, encodeSecret, SECRET_BLOCK } from '../../src/utils/accountSecret'

vi.mock('../../src/api/documents', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/documents')>(),
	fetchDocuments: vi.fn(),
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

/**
 * Document de secret lié au compte.
 *
 * @param id Identifiant du document.
 * @returns Le document de la liste.
 */
function secretDocument(id: string): EvidenceDocument {
	return { id, name: 'secret-admin.txt', mime: 'text/plain', superseded: false, links: [{ type: 'scope_object', id: 'A1' }] } as unknown as EvidenceDocument
}

/** Secret déjà déposé pour le compte. */
const SECRET = secretDocument('D1')

let pinia: Pinia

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
		global: { plugins: [i18n, pinia] },
	})
}

/**
 * Ouvre la saisie, tape le secret et l'envoie.
 *
 * @param wrapper Composant monté.
 * @param value Secret saisi.
 */
async function submitSecret(wrapper: ReturnType<typeof mountSecret>, value: string): Promise<void> {
	await wrapper.get('button[aria-expanded]').trigger('click')
	await wrapper.get('input[type="password"]').setValue(value)
	await wrapper.get('form').trigger('submit')
	await flushPromises()
}

beforeEach(() => {
	pinia = createPinia()
	setActivePinia(pinia)
	vi.mocked(fetchDocuments).mockReset().mockResolvedValue([])
	vi.mocked(uploadEvidence).mockReset()
	vi.mocked(uploadVersion).mockReset()
	vi.mocked(openEvidence).mockReset()
})

describe('encodeSecret et decodeSecret', () => {
	it('enveloppent le secret dans un bloc de taille fixe et le rendent intact', () => {
		for (const secret of ['a', 'Pa55-API!', 'mot de passe accentué  ', '{"secret":"leurre"}']) {
			const encoded = encodeSecret(secret)
			expect(new TextEncoder().encode(encoded)).toHaveLength(SECRET_BLOCK)
			expect(decodeSecret(encoded)).toBe(secret)
		}
	})

	it('passent au bloc suivant pour un long secret', () => {
		const long = 'é'.repeat(600)

		expect(new TextEncoder().encode(encodeSecret(long)).length).toBe(2 * SECRET_BLOCK)
		expect(decodeSecret(encodeSecret(long))).toBe(long)
	})

	it('rendent tel quel un texte qui n\'est pas une enveloppe', () => {
		expect(decodeSecret('hunter2')).toBe('hunter2')
		expect(decodeSecret('{"autre": 1}')).toBe('{"autre": 1}')
	})
})

describe('AccountSecret', () => {
	it('chiffre la saisie enveloppée et la dépose dans la GED, liée au compte', async () => {
		vi.mocked(uploadEvidence).mockResolvedValue(SECRET)
		const wrapper = mountSecret(null)

		await submitSecret(wrapper, 'S3cr3t!')

		const [testId, file, links, check, confirm] = vi.mocked(uploadEvidence).mock.calls[0] ?? []
		expect(testId).toBe('T')
		expect(file?.type).toBe('text/plain')
		expect(file?.size).toBe(SECRET_BLOCK)
		expect(decodeSecret(await file?.text() ?? '')).toBe('S3cr3t!')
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

		await submitSecret(wrapper, 'N0uveau')

		expect(uploadEvidence).not.toHaveBeenCalled()
		expect(vi.mocked(uploadVersion).mock.calls[0]?.[0]).toBe('D1')
		expect(decodeSecret(await vi.mocked(uploadVersion).mock.calls[0]?.[1].text() ?? '')).toBe('N0uveau')
	})

	it('remplace, sans le doubler, un secret déposé entre-temps par un collègue', async () => {
		vi.mocked(fetchDocuments).mockResolvedValue([secretDocument('D2')])
		vi.mocked(uploadVersion).mockResolvedValue(SECRET)
		const wrapper = mountSecret(null)

		await submitSecret(wrapper, 'N0uveau')

		expect(fetchDocuments).toHaveBeenCalledWith('T')
		expect(uploadEvidence).not.toHaveBeenCalled()
		expect(vi.mocked(uploadVersion).mock.calls[0]?.[0]).toBe('D2')
	})

	it('relit la liste et garde la saisie quand la version a été remplacée entre-temps', async () => {
		vi.mocked(uploadVersion).mockRejectedValue(new ApiError(409, 'conflict', 'Conflit'))
		const wrapper = mountSecret(SECRET)

		await submitSecret(wrapper, 'N0uveau')

		expect(wrapper.get('[role="alert"]').text()).toBe(i18n.global.t('secrets.conflict'))
		expect(wrapper.emitted('saved')).toHaveLength(1)
		expect((wrapper.get('input[type="password"]').element as HTMLInputElement).value).toBe('N0uveau')
	})

	it('referme la saisie par « Annuler » et oublie le secret tapé comme l\'erreur', async () => {
		vi.mocked(uploadVersion).mockRejectedValue(new ApiError(409, 'conflict', 'Conflit'))
		const wrapper = mountSecret(SECRET)
		await submitSecret(wrapper, 'N0uveau')

		await wrapper.get('form button[type="button"]').trigger('click')

		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
		await wrapper.get('button[aria-expanded]').trigger('click')
		expect((wrapper.get('input[type="password"]').element as HTMLInputElement).value).toBe('')
	})

	it('déchiffre le secret à la demande, puis le masque', async () => {
		vi.mocked(openEvidence).mockResolvedValue({ document: SECRET as unknown as EvidenceDocumentDetail, plain: new Blob([encodeSecret('S3cr3t!')]) })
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

	it('oublie le clair au verrouillage du coffre et à une nouvelle version', async () => {
		vi.mocked(openEvidence).mockResolvedValue({ document: SECRET as unknown as EvidenceDocumentDetail, plain: new Blob([encodeSecret('S3cr3t!')]) })
		const auth = useAuthStore()
		auth.vaultUnlocked = true
		const wrapper = mountSecret(SECRET, false)

		await wrapper.get('button[aria-pressed]').trigger('click')
		await flushPromises()
		expect(wrapper.find('code').exists()).toBe(true)
		auth.vaultUnlocked = false
		await flushPromises()
		expect(wrapper.find('code').exists()).toBe(false)

		auth.vaultUnlocked = true
		await wrapper.get('button[aria-pressed]').trigger('click')
		await flushPromises()
		await wrapper.setProps({ secret: secretDocument('D3') })
		expect(wrapper.find('code').exists()).toBe(false)
	})

	it('explique un dépôt impossible faute de clé dans l\'équipe', async () => {
		vi.mocked(uploadEvidence).mockRejectedValue(new NoTeamKeyError())
		const wrapper = mountSecret(null)

		await submitSecret(wrapper, 'S3cr3t!')

		expect(wrapper.get('[role="alert"]').text()).toBe(i18n.global.t('documents.noTeamKey'))
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('n\'offre rien à un lecteur quand aucun secret ne lui est accessible', () => {
		const wrapper = mountSecret(null, false)

		expect(wrapper.findAll('button')).toHaveLength(0)
		expect(wrapper.text()).toBe(i18n.global.t('secrets.none'))
	})
})
