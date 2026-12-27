/**
 * Départ d'un utilisateur (ged-chiffree-9) : un rechiffrement à traiter ouvre
 * une session de remplacement puis rechiffre le document dans le navigateur ;
 * un échec abandonne la session et lève RekeyFailedError (l'élément reste à
 * relancer) ; les suppressions et retraits portent la confirmation du dernier
 * détenteur. Désactivation d'un compte : simple par défaut, ou pour incident
 * après lecture de l'impact sur les contenus chiffrés.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '../../src/i18n'
import type { CurrentUser } from '../../src/stores/auth'

const client = vi.hoisted(() => ({
	getJson: vi.fn(),
	postJson: vi.fn(),
	postForm: vi.fn(),
	deleteJson: vi.fn(),
	API_BASE: '/api/v1',
}))
const crypto = vi.hoisted(() => ({ encryptEvidenceFile: vi.fn(), decryptEvidenceFile: vi.fn(), shareEvidenceKeysWith: vi.fn() }))

vi.mock('../../src/api/client', () => client)
vi.mock('../../src/crypto', () => crypto)

const documents = await import('../../src/api/documents')
const { fetchReencryptions, reencryptItem } = await import('../../src/api/departures')
const { deleteUser, deactivateForIncident } = await import('../../src/api/accounts')
const { removeMember } = await import('../../src/api/testMembers')
const { useAuthStore } = await import('../../src/stores/auth')
const { default: UsersView } = await import('../../src/views/UsersView.vue')

/** Élément à traiter, tel que le renvoie l'API. */
const ITEM = {
	id: 'ITEM',
	request_id: 'REQ',
	reason: 'deleted' as const,
	departed: 'Sam',
	reminders: 0,
	document: { id: 'DOC', name: 'preuve.png', plain_size: 12, cipher_size: 300 },
	created_at: '2026-12-15T10:00:00Z',
}

describe('reencryptItem', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		client.postJson.mockImplementation(async (path: string) => ({
			data: path.endsWith('/replacement')
				? { replacement: { id: 'NEW', part_size: 16 }, recipients: [{ user_id: 1, public_key: 'clé 1', key_fingerprint: 'aa' }] }
				: { id: 'DOC', status: 'ready' },
		}))
		client.getJson.mockResolvedValue({ data: { id: 'DOC', name: 'preuve.png', mime: 'image/png', pkesk: 'UEtFU0s=', cipher_hash: 'ab' } })
		client.postForm.mockResolvedValue({ data: {} })
		client.deleteJson.mockResolvedValue(null)
	})

	it('ouvre la session de remplacement et rechiffre pour les détenteurs restants', async () => {
		crypto.decryptEvidenceFile.mockResolvedValue(new Blob(['clair']))
		crypto.encryptEvidenceFile.mockImplementation(async (_plain: Blob, recipients: unknown[], uploadPart: (part: Uint8Array, index: number) => Promise<void>) => {
			expect(recipients).toEqual([{ userId: 1, publicKey: 'clé 1', fingerprint: 'aa' }])
			await uploadPart(new Uint8Array(4), 0)
			return { cipherSize: 4, cipherHash: 'cd'.repeat(32), keyring: [{ userId: 1, pkesk: 'TkVX' }] }
		})

		await reencryptItem(ITEM)

		expect(client.postJson).toHaveBeenNthCalledWith(1, '/reencryption-items/ITEM/replacement')
		expect(client.postForm).toHaveBeenCalledWith('/documents/NEW/parts/0', expect.any(FormData))
		expect(client.postJson).toHaveBeenLastCalledWith('/documents/NEW/complete', {
			cipher_size: 4,
			cipher_hash: 'cd'.repeat(32),
			keyring: [{ user_id: 1, pkesk: 'TkVX' }],
		})
	})

	it('abandonne la session et laisse l’élément à relancer si le rechiffrement échoue', async () => {
		crypto.decryptEvidenceFile.mockRejectedValue(new Error('clé absente'))

		await expect(reencryptItem(ITEM)).rejects.toBeInstanceOf(documents.RekeyFailedError)
		expect(client.deleteJson).toHaveBeenCalledWith('/documents/NEW/upload')
	})
})

describe('départs', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		client.deleteJson.mockResolvedValue(null)
		client.postJson.mockResolvedValue({ data: { id: 3 } })
	})

	it('lit les éléments à traiter et l’avancement', async () => {
		client.getJson.mockResolvedValue({ data: [ITEM], meta: { progress: null } })

		expect(await fetchReencryptions('TEST')).toEqual({ items: [ITEM], progress: null })
		expect(client.getJson).toHaveBeenCalledWith('/tests/TEST/reencryptions')
	})

	it('transmet la confirmation du dernier détenteur', async () => {
		await deleteUser(3, true)
		await removeMember('TEST', 3)
		await deactivateForIncident(3, true)

		expect(client.deleteJson).toHaveBeenNthCalledWith(1, '/users/3', { confirm_last_holder: true })
		expect(client.deleteJson).toHaveBeenNthCalledWith(2, '/tests/TEST/members/3', { confirm_last_holder: false })
		expect(client.postJson).toHaveBeenCalledWith('/users/3/deactivate', { incident: true, confirm_last_holder: true })
	})
})

describe('désactivation d’un compte', () => {
	/** Compte actif, sans coffre : la désactivation est sa seule action. */
	const SAM = {
		id: 3,
		name: 'Sam',
		email: 'sam@example.org',
		status: 'active',
		is_instance_admin: false,
		two_factor_enabled: false,
		has_vault: false,
		locked_until: null,
		deactivated_at: null,
		activation_expires_at: null,
		tenants: [],
	}

	beforeEach(() => {
		vi.resetAllMocks()
		client.postJson.mockResolvedValue({ data: SAM })
		client.getJson.mockImplementation(async (path: string) => {
			if (path === '/users/3/departure-impact') {
				return { data: { sole_holder_documents: [{ id: 'DOC', name: 'preuve.png', test_id: 'TEST', test: 'PT-1' }], tests: { open: 1, validated: 0 } } }
			}

			return { data: path.startsWith('/users') ? [SAM] : [] }
		})
	})

	/**
	 * Monte l'écran des utilisateurs pour un administrateur et ouvre la
	 * confirmation de désactivation de Sam.
	 *
	 * @returns L'écran monté.
	 */
	async function openDeactivation() {
		const pinia = createPinia()
		useAuthStore(pinia).user = { id: 1, is_instance_admin: true } as CurrentUser
		const wrapper = mount(UsersView, { global: { plugins: [i18n, pinia] } })
		await flushPromises()
		await wrapper.get('td.row-actions button').trigger('click')

		return wrapper
	}

	it('désactive simplement par défaut, sans lire l’impact, après confirmation', async () => {
		const wrapper = await openDeactivation()
		expect(client.postJson).not.toHaveBeenCalled()

		await wrapper.get('[role="alertdialog"]').trigger('submit')
		await flushPromises()

		expect(client.postJson).toHaveBeenCalledExactlyOnceWith('/users/3/deactivate')
		expect(client.getJson).not.toHaveBeenCalledWith('/users/3/departure-impact')
		expect(wrapper.find('[role="alertdialog"]').exists()).toBe(false)
	})

	it('pour un incident, exige la confirmation du dernier détenteur', async () => {
		const wrapper = await openDeactivation()
		await wrapper.findAll('[role="alertdialog"] input[type="radio"]')[1]!.setValue(true)
		await flushPromises()
		const submit = wrapper.get('[role="alertdialog"] button[type="submit"]')
		expect(submit.attributes('disabled')).toBeDefined()

		await wrapper.get('[role="alertdialog"] input[type="checkbox"]').setValue(true)
		expect(submit.attributes('disabled')).toBeUndefined()
		await wrapper.get('[role="alertdialog"]').trigger('submit')
		await flushPromises()

		expect(client.postJson).toHaveBeenCalledExactlyOnceWith('/users/3/deactivate', { incident: true, confirm_last_holder: true })
	})
})
