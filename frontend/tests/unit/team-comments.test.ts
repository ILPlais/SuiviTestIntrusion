/**
 * Commentaires d'équipe et mentions (deroulement-4) : découpage du texte
 * autour des mentions, mentions envoyées seulement si elles figurent encore
 * dans le texte, texte hostile affiché comme du texte, fil masqué au client
 * final (403).
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../src/api/client'
import { fetchThread, postComment, threadPath, type TeamComment } from '../../src/api/comments'
import TeamComments from '../../src/components/TeamComments.vue'
import { i18n } from '../../src/i18n'
import { mentionedIds, mentionSegments } from '../../src/utils/mentions'

vi.mock('../../src/api/comments', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/comments')>(),
	fetchThread: vi.fn(),
	postComment: vi.fn(),
	deleteComment: vi.fn(),
}))

/** Membres de l'équipe du test. */
const MEMBERS = [{ id: 1, name: 'Anne' }, { id: 2, name: 'Anne Marie' }, { id: 3, name: 'Bob Leroy' }]

/**
 * Commentaire du fil pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Un commentaire complet.
 */
function comment(fields: Partial<TeamComment>): TeamComment {
	return { id: 'C1', body: 'Bonjour', author: 'Alice Durand', mentions: [], created_at: '2026-12-21T08:00:00Z', can_delete: false, ...fields }
}

describe('mentions', () => {
	it('isole les mentions, le nom le plus long d’abord', () => {
		expect(mentionSegments('Vu avec @Anne Marie et @Anne, pas @Zoé.', ['Anne', 'Anne Marie'])).toEqual([
			{ text: 'Vu avec ', mention: false },
			{ text: '@Anne Marie', mention: true },
			{ text: ' et ', mention: false },
			{ text: '@Anne', mention: true },
			{ text: ', pas @Zoé.', mention: false },
		])
		expect(mentionSegments('', ['Anne'])).toEqual([])
	})

	it('ne garde que les membres encore cités', () => {
		expect(mentionedIds('Pour @Bob Leroy', MEMBERS)).toEqual([3])
		expect(mentionedIds('Pour @Anne Marie', MEMBERS)).toEqual([2])
		expect(mentionedIds('@Anne et @Anne Marie', MEMBERS)).toEqual([1, 2])
	})

	it('donne le chemin de chaque fil', () => {
		expect(threadPath({ kind: 'test', id: 'T' })).toBe('/tests/T/comments')
		expect(threadPath({ kind: 'task', id: 'K' })).toBe('/tasks/K/comments')
		expect(threadPath({ kind: 'vulnerability', id: 'V' })).toBe('/vulnerabilities/V/comments')
		expect(threadPath({ kind: 'remediation', vulnerabilityId: 'V' })).toBe('/vulnerabilities/V/remediation/comments')
	})
})

describe('TeamComments', () => {
	beforeEach(() => {
		vi.mocked(fetchThread).mockReset()
		vi.mocked(postComment).mockReset()
	})

	/**
	 * Monte le fil d'une tâche, une fois le chargement terminé.
	 *
	 * @returns Le composant monté.
	 */
	async function mountThread() {
		const wrapper = mount(TeamComments, {
			props: { subject: { kind: 'task', id: 'K' }, idPrefix: 'fil' },
			global: { plugins: [i18n] },
		})
		await flushPromises()

		return wrapper
	}

	it('affiche un texte hostile comme du texte et met les mentions en valeur', async () => {
		vi.mocked(fetchThread).mockResolvedValue({
			comments: [comment({ body: '<img src=x onerror=alert(1)> @Bob Leroy', mentions: [{ id: 3, name: 'Bob Leroy' }] })],
			mentionable: MEMBERS,
		})
		const wrapper = await mountThread()

		expect(wrapper.find('img').exists()).toBe(false)
		expect(wrapper.find('.comment-body').text()).toContain('<img src=x onerror=alert(1)>')
		expect(wrapper.find('.mention').text()).toBe('@Bob Leroy')
	})

	it('envoie les mentions choisies et toujours présentes', async () => {
		vi.mocked(fetchThread).mockResolvedValue({ comments: [], mentionable: MEMBERS })
		vi.mocked(postComment).mockResolvedValue(comment({ id: 'C2', body: 'Regarde @Bob Leroy', mentions: [{ id: 3, name: 'Bob Leroy' }] }))
		const wrapper = await mountThread()

		// La saisie s'ouvre à la demande, et se referme après l'envoi.
		expect(wrapper.find('form').exists()).toBe(false)
		await wrapper.get('button').trigger('click')
		await wrapper.find('textarea').setValue('Regarde')
		await wrapper.find('select').setValue('3')
		await wrapper.find('select').setValue('1')
		expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('Regarde @Bob Leroy @Anne ')
		// « @Anne » effacée avant l'envoi : seule la mention de Bob part.
		await wrapper.find('textarea').setValue('Regarde @Bob Leroy')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(postComment).toHaveBeenCalledWith({ kind: 'task', id: 'K' }, 'Regarde @Bob Leroy', [3])
		expect(wrapper.findAll('li')).toHaveLength(1)
		expect(wrapper.find('form').exists()).toBe(false)
	})

	it('se masque pour qui n’a pas accès au fil', async () => {
		vi.mocked(fetchThread).mockRejectedValue(new ApiError(403, 'forbidden', 'Interdit'))
		const wrapper = await mountThread()

		expect(wrapper.find('section').exists()).toBe(false)
	})
})
