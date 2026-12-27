/**
 * Historique des modifications (deroulement-5) : champs et valeurs connus
 * traduits, dates locales, texte hostile affiché comme du texte, tableau
 * masqué au client final (403), relecture à chaque révision de l'entité.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../src/api/client'
import { fetchHistory, type HistoryEntry } from '../../src/api/history'
import ChangeHistory from '../../src/components/ChangeHistory.vue'
import { i18n } from '../../src/i18n'

vi.mock('../../src/api/history', () => ({ fetchHistory: vi.fn() }))

/**
 * Ligne de l'historique pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Une ligne complète.
 */
function entry(fields: Partial<HistoryEntry>): HistoryEntry {
	return { id: 'H1', subject_type: 'task', subject_id: 'K', field: 'title', old_value: 'Avant', new_value: 'Après', author: 'Alice Durand', changed_at: '2026-12-21T08:00:00Z', ...fields }
}

/**
 * Monte l'historique d'une tâche, une fois le chargement terminé.
 *
 * @param revision Révision de la tâche.
 * @returns Le composant monté.
 */
async function mountHistory(revision = 1) {
	const wrapper = mount(ChangeHistory, {
		props: { testId: 'T', type: 'task', subjectId: 'K', idPrefix: 'hist', revision },
		global: { plugins: [i18n] },
	})
	await flushPromises()

	return wrapper
}

describe('ChangeHistory', () => {
	beforeEach(() => {
		vi.mocked(fetchHistory).mockReset()
	})

	it('traduit les champs et les valeurs connus', async () => {
		vi.mocked(fetchHistory).mockResolvedValue([
			entry({ id: 'H1', field: 'status', old_value: 'todo', new_value: 'in_progress' }),
			entry({ id: 'H2', field: 'phase_id', old_value: 'reconnaissance', new_value: 'Restitution' }),
			entry({ id: 'H3', field: 'description', old_value: null, new_value: '<script>alert(1)</script>' }),
		])
		const wrapper = await mountHistory()
		// Replié à l'ouverture de l'écran.
		expect(wrapper.find('table').exists()).toBe(false)
		await wrapper.get('button').trigger('click')
		const rows = wrapper.findAll('tbody tr').map((row) => row.findAll('td').map((cell) => cell.text()))

		expect(fetchHistory).toHaveBeenCalledWith('T', 'task', 'K')
		expect(rows[0]?.slice(1)).toEqual(['Alice Durand', 'Statut', 'À faire', 'En cours'])
		expect(rows[1]?.slice(2)).toEqual(['Phase', 'Reconnaissance', 'Restitution'])
		expect(rows[2]?.slice(3)).toEqual(['—', '<script>alert(1)</script>'])
		expect(wrapper.find('script').exists()).toBe(false)
	})

	it('relit l’historique à chaque révision', async () => {
		vi.mocked(fetchHistory).mockResolvedValue([])
		const wrapper = await mountHistory(1)
		await wrapper.setProps({ revision: 2 })
		await flushPromises()

		expect(fetchHistory).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).toContain('Aucune modification')
	})

	it('se masque pour qui n’a pas accès à l’historique', async () => {
		vi.mocked(fetchHistory).mockRejectedValue(new ApiError(403, 'forbidden', 'Interdit'))
		const wrapper = await mountHistory()

		expect(wrapper.find('section').exists()).toBe(false)
	})
})
