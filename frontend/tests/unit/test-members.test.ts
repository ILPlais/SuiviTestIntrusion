/**
 * Équipe d'un test (engagement-9) : présentation des empreintes de clés pour la
 * vérification hors bande (11.11, Points de vigilance), affectation d'un membre
 * ouverte à la demande.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../src/api/client'
import { addMember, fetchCandidates, fetchMembers, groupFingerprint, type TestMemberCandidate } from '../../src/api/testMembers'
import TestTeam from '../../src/components/TestTeam.vue'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

vi.mock('../../src/api/testMembers', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/testMembers')>(),
	fetchMembers: vi.fn(),
	fetchCandidates: vi.fn(),
	addMember: vi.fn(),
}))

describe('groupFingerprint', () => {
	it('découpe une empreinte v6 en groupes de quatre caractères majuscules', () => {
		const fingerprint = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90'

		expect(groupFingerprint(fingerprint)).toBe('A1B2 C3D4 E5F6 0718 293A 4B5C 6D7E 8F90 A1B2 C3D4 E5F6 0718 293A 4B5C 6D7E 8F90')
	})

	it('garde un dernier groupe incomplet', () => {
		expect(groupFingerprint('abcdef')).toBe('ABCD EF')
	})

	it('rend une chaîne vide pour une empreinte vide', () => {
		expect(groupFingerprint('')).toBe('')
	})
})

describe('TestTeam', () => {
	/** Compte affectable. */
	const ALEX: TestMemberCandidate = { user_id: 7, name: 'Alex Durand', role: 'tester', key_fingerprint: null }

	beforeEach(() => {
		vi.mocked(fetchMembers).mockReset().mockResolvedValue([])
		vi.mocked(fetchCandidates).mockReset().mockResolvedValue([ALEX])
		vi.mocked(addMember).mockReset()
	})

	/**
	 * Monte l'équipe pour un chef de projet, une fois le chargement terminé.
	 *
	 * @returns Le composant monté.
	 */
	async function mountTeam() {
		const wrapper = mount(TestTeam, {
			props: { testId: 'T', canManage: true },
			global: { plugins: [i18n] },
		})
		await flushPromises()

		return wrapper
	}

	it('ouvre l’affectation à la demande et la referme après un succès', async () => {
		vi.mocked(addMember).mockResolvedValue({ user_id: 7, name: 'Alex Durand', role: 'tester', public_key: null, key_fingerprint: null })
		const wrapper = await mountTeam()
		expect(wrapper.find('form').exists()).toBe(false)

		await wrapper.get('button').trigger('click')
		expect(wrapper.text()).not.toContain(fr.team.open)
		await wrapper.get('select').setValue(7)
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(addMember).toHaveBeenCalledWith('T', 7)
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.get('[role="status"]').text()).toBe(fr.team.added)
	})

	it('garde l’affectation ouverte, avec le compte choisi, en cas d’erreur', async () => {
		vi.mocked(addMember).mockRejectedValue(new ApiError(422, 'validation_failed', 'Compte refusé'))
		const wrapper = await mountTeam()
		await wrapper.get('button').trigger('click')
		await wrapper.get('select').setValue(7)
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(wrapper.get('[role="alert"]').text()).toBe('Compte refusé')
		expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('7')
	})

	it('dit seulement qu’aucun compte n’est à affecter quand la liste est vide', async () => {
		vi.mocked(fetchCandidates).mockResolvedValue([])
		const wrapper = await mountTeam()

		expect(wrapper.text()).toContain(fr.team.noCandidate)
		expect(wrapper.find('button').exists()).toBe(false)
	})
})
