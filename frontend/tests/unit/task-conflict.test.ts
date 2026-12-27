/**
 * Verrou optimiste de la fiche d'une tâche (deroulement-2, 11.08) : après un
 * conflit, l'avertissement prend le focus et la saisie reste ; un statut visé
 * qui n'est plus permis n'est jamais remplacé d'office ; une prise refusée
 * n'annonce pas un conflit de saisie ; un compte devenu indisponible sort de
 * l'attribution en préparation. Statut et attribution s'ouvrent à la demande.
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError } from '../../src/api/client'
import type { PenetrationTest } from '../../src/api/penetrationTests'
import { assignTask, changeTaskStatus, claimTask, fetchTask, type TaskDetail } from '../../src/api/tasks'
import { TEST_CONTEXT } from '../../src/api/testContext'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'
import TaskView from '../../src/views/TaskView.vue'

vi.mock('../../src/api/tasks', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/tasks')>(),
	assignTask: vi.fn(),
	changeTaskStatus: vi.fn(),
	claimTask: vi.fn(),
	fetchTask: vi.fn(),
}))
// Fil de commentaires de la fiche (deroulement-4) : vide, sans appel réseau.
vi.mock('../../src/api/comments', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/comments')>(),
	fetchThread: vi.fn().mockResolvedValue({ comments: [], mentionable: [] }),
}))
// Historique des modifications de la fiche (deroulement-5) : vide.
vi.mock('../../src/api/history', () => ({ fetchHistory: vi.fn().mockResolvedValue([]) }))
// Exécutions d'outils de la tâche (deroulement-6) : aucune.
vi.mock('../../src/api/executions', () => ({
	fetchTools: vi.fn().mockResolvedValue({ tools: [], languages: [], displayLimit: 1024, importMaxSize: 1024 }),
	fetchExecutions: vi.fn().mockResolvedValue({ executions: [], displayLimit: 1024 }),
}))

/** Tâche en cours, libre, vue par un testeur ; version 1. */
const TASK: TaskDetail = {
	id: 'T1',
	test_id: 'TEST',
	phase_id: 'P1',
	number: 1,
	reference: 'T-001',
	title: 'Injection SQL',
	description: null,
	status: 'in_progress',
	status_reason: null,
	result: 'inconclusive',
	planned_start: null,
	planned_end: null,
	actual_start: null,
	actual_end: null,
	time_spent: null,
	assignees: [],
	unattended: false,
	objectives: [],
	scope_objects: [],
	vulnerabilities: [],
	created_at: '2026-12-21T08:00:00Z',
	updated_at: '2026-12-21T08:00:00Z',
	updated_by: 'Alice Durand',
	version: 1,
	can_manage: true,
	can_delete: false,
	can_assign: false,
	can_claim: true,
	transitions: ['blocked', 'done', 'abandoned'],
	assignable: [],
	status_changes: [],
} as unknown as TaskDetail

/** Refus d'une version dépassée. */
const CONFLICT = new ApiError(409, 'conflict', 'Cette fiche a été modifiée entre-temps.')

/**
 * Monte la fiche de la tâche dans la page, pour que le focus soit observable.
 *
 * @param task Fiche renvoyée au chargement.
 * @returns Le composant monté, une fois la fiche affichée.
 */
async function openTask(task: TaskDetail): Promise<VueWrapper> {
	vi.mocked(fetchTask).mockResolvedValueOnce(task)
	const test = ref({ id: 'T', phases: [{ id: 'P1', code: 'exploitation', name: null, position: 1, active: true }] } as unknown as PenetrationTest)
	const router = createRouter({
		history: createMemoryHistory(),
		routes: [
			{ path: '/tests/:id', name: 'test-progress', component: { template: '<p />' } },
			{ path: '/fiche', name: 'vulnerability', component: { template: '<p />' } },
		],
	})
	const wrapper = mount(TaskView, {
		attachTo: document.body,
		props: { id: 'T', taskId: 'T1' },
		global: {
			plugins: [i18n, router, createPinia()],
			provide: { [TEST_CONTEXT as symbol]: { test, refresh: vi.fn(), pendingShares: ref(0), refreshShares: vi.fn() } },
		},
	})
	await flushPromises()

	return wrapper
}

/**
 * Bouton portant un texte.
 *
 * @param wrapper Fiche montée.
 * @param text Texte du bouton.
 * @returns Le bouton trouvé.
 */
function button(wrapper: VueWrapper, text: string) {
	return wrapper.findAll('button').filter((candidate) => candidate.text() === text)[0]!
}

describe('changement de statut à la demande', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		document.body.replaceChildren()
	})

	it('s\'ouvre sans statut choisi d\'avance, et s\'annule', async () => {
		const wrapper = await openTask(TASK)
		expect(wrapper.find('#tache-statut').exists()).toBe(false)

		await button(wrapper, fr.tasks.changeStatus).trigger('click')
		expect((wrapper.get('#tache-statut').element as HTMLSelectElement).value).toBe('')
		await wrapper.get('#tache-statut').setValue('done')
		await button(wrapper, fr.common.cancel).trigger('click')
		expect(wrapper.find('#tache-statut').exists()).toBe(false)

		await button(wrapper, fr.tasks.changeStatus).trigger('click')
		expect((wrapper.get('#tache-statut').element as HTMLSelectElement).value).toBe('')
		expect(vi.mocked(changeTaskStatus)).not.toHaveBeenCalled()
	})
})

describe('conflit sur la fiche d\'une tâche', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		document.body.replaceChildren()
	})

	it('garde le statut et le résultat préparés, et l\'avertissement prend le focus', async () => {
		const wrapper = await openTask(TASK)
		await button(wrapper, fr.tasks.changeStatus).trigger('click')
		await wrapper.get('#tache-statut').setValue('done')
		await wrapper.get('#tache-resultat-fin').setValue('not_vulnerable')
		vi.mocked(changeTaskStatus).mockRejectedValueOnce(CONFLICT)
		vi.mocked(fetchTask).mockResolvedValueOnce({ ...TASK, description: 'Bob', version: 2, updated_by: 'Bob Leroy' })
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		const warning = wrapper.get('[role=alert]')
		expect(warning.text()).toContain('Bob Leroy a modifié cette tâche')
		expect(document.activeElement).toBe(warning.element)
		expect((wrapper.get('#tache-statut').element as HTMLSelectElement).value).toBe('done')
		expect((wrapper.get('#tache-resultat-fin').element as HTMLSelectElement).value).toBe('not_vulnerable')

		vi.mocked(changeTaskStatus).mockResolvedValueOnce({ ...TASK, status: 'done', result: 'not_vulnerable', version: 3, transitions: ['in_progress'] })
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(vi.mocked(changeTaskStatus)).toHaveBeenLastCalledWith('T1', 'done', null, 'not_vulnerable', 2)
		expect(wrapper.find('[role=alert]').exists()).toBe(false)
		// Appliqué, le changement de statut se referme.
		expect(wrapper.find('#tache-statut').exists()).toBe(false)
	})

	it('demande un nouveau choix quand le statut visé n\'est plus permis', async () => {
		const wrapper = await openTask(TASK)
		await button(wrapper, fr.tasks.changeStatus).trigger('click')
		await wrapper.get('#tache-statut').setValue('done')
		vi.mocked(changeTaskStatus).mockRejectedValueOnce(CONFLICT)
		vi.mocked(fetchTask).mockResolvedValueOnce({ ...TASK, status: 'done', version: 2, updated_by: 'Bob Leroy', transitions: ['in_progress'] })
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect((wrapper.get('#tache-statut').element as HTMLSelectElement).value).toBe('')
		expect(wrapper.get('[role=alert]').text()).toContain(fr.tasks.conflictStatus)
		// Un second clic n'applique pas une transition que personne n'a demandée.
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(vi.mocked(changeTaskStatus)).toHaveBeenCalledTimes(1)
	})

	it('annonce qu\'un collègue a pris la tâche, sans conflit de saisie', async () => {
		const wrapper = await openTask(TASK)
		vi.mocked(claimTask).mockRejectedValueOnce(CONFLICT)
		vi.mocked(fetchTask).mockResolvedValueOnce({ ...TASK, version: 2, can_claim: false, assignees: [{ id: 2, name: 'Bob Leroy', available: true }], updated_by: 'Bob Leroy' })
		await button(wrapper, fr.tasks.claim).trigger('click')
		await flushPromises()

		expect(wrapper.findAll('[role=alert]').map((alert) => alert.text())).toEqual([fr.tasks.claimConflict.replace('{reference}', 'T-001')])
	})

	it('retire de l\'attribution un compte devenu indisponible', async () => {
		const alice = { id: 1, name: 'Alice Durand' }
		const bob = { id: 2, name: 'Bob Leroy' }
		const wrapper = await openTask({ ...TASK, can_assign: true, assignable: [alice, bob] })
		await button(wrapper, fr.tasks.assignOpen).trigger('click')
		for (const box of wrapper.findAll('input[type=checkbox]')) {
			await box.setValue(true)
		}
		vi.mocked(assignTask).mockRejectedValueOnce(new ApiError(422, 'validation_failed', 'Refus', { user_ids: ['Compte inactif'] }))
		vi.mocked(fetchTask).mockResolvedValueOnce({ ...TASK, can_assign: true, assignable: [alice] })
		await button(wrapper, fr.tasks.assign).element.closest('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
		await flushPromises()
		expect(wrapper.text()).toContain('Compte inactif')

		vi.mocked(assignTask).mockResolvedValueOnce({ ...TASK, can_assign: true, assignable: [alice], assignees: [{ ...alice, available: true }], version: 2 })
		await button(wrapper, fr.tasks.assign).element.closest('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
		await flushPromises()
		expect(vi.mocked(assignTask)).toHaveBeenLastCalledWith('T1', [1], 1)
	})
})
