/**
 * Exécutions d'outils d'une tâche (deroulement-6) : métadonnées listées,
 * contenu déchiffré à la demande et tronqué au-delà de la taille d'affichage,
 * saisie chiffrée après la déclaration, exécution retirée si son contenu n'a
 * pas pu être déposé, modification ouverte sous l'exécution concernée, section
 * masquée au client final.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../src/api/client'
import {
	createExecution,
	deleteExecution,
	fetchExecutions,
	fetchTools,
	openExecutionContent,
	saveExecutionContent,
	type ToolExecution,
} from '../../src/api/executions'
import type { Phase } from '../../src/api/penetrationTests'
import ToolExecutions from '../../src/components/ToolExecutions.vue'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

vi.mock('../../src/api/executions', () => ({
	createExecution: vi.fn(),
	createTool: vi.fn(),
	deleteExecution: vi.fn().mockResolvedValue(undefined),
	downloadOutput: vi.fn(),
	fetchExecutions: vi.fn(),
	fetchTools: vi.fn(),
	openExecutionContent: vi.fn(),
	saveExecutionContent: vi.fn(),
	updateExecution: vi.fn(),
}))
vi.mock('../../src/api/tasks', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/tasks')>(),
	fetchLinkCandidates: vi.fn().mockResolvedValue({ objectives: [], scopeObjects: [], vulnerabilities: [] }),
}))

const PHASES: Phase[] = [{ id: 'P1', code: 'reconnaissance', name: null, position: 1, active: true }]

const NMAP = { id: 'O1', name: 'Nmap', url: 'https://nmap.org/', command_language: 'bash', output_language: null, last_version: '7.95' }

/**
 * Exécution pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Une exécution complète.
 */
function execution(fields: Partial<ToolExecution> = {}): ToolExecution {
	return {
		id: 'E1',
		reference: 'X-001',
		number: 1,
		tool: { id: 'O1', name: 'Nmap', url: null, command_language: 'bash', output_language: null },
		tool_version: '7.95',
		phase_id: 'P1',
		author: 'Alice Durand',
		started_at: '2026-12-21T09:00:00Z',
		ended_at: null,
		command_language: 'bash',
		output_language: null,
		origin: 'entry',
		import_format: null,
		import_name: null,
		tasks: [{ id: 'K', reference: 'T-001', title: 'Cartographie' }],
		vulnerabilities: [],
		scope_objects: [{ id: 'S1', label: '203.0.113.10', type: 'host' }],
		content: { document_id: 'D1', plain_size: 1024, has_key: true },
		can_edit: true,
		created_at: '2026-12-21T09:00:00Z',
		...fields,
	}
}

/**
 * Monte la section des exécutions d'une tâche, une fois le chargement terminé.
 *
 * @returns Le composant monté.
 */
async function mountExecutions() {
	const wrapper = mount(ToolExecutions, {
		props: { testId: 'T', phases: PHASES, filter: { task_id: 'K' }, canCreate: true, defaultPhaseId: 'P1', idPrefix: 'exec' },
		global: { plugins: [i18n] },
		attachTo: document.body,
	})
	await flushPromises()

	return wrapper
}

describe('ToolExecutions', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.clearAllMocks()
		vi.mocked(fetchTools).mockResolvedValue({ tools: [NMAP], languages: ['bash', 'http'], displayLimit: 8, importMaxSize: 1024 })
	})

	it('liste les métadonnées et affiche le contenu déchiffré, tronqué', async () => {
		vi.mocked(fetchExecutions).mockResolvedValue({ executions: [execution()], displayLimit: 8 })
		vi.mocked(openExecutionContent).mockResolvedValue({ command: 'nmap -sV 203.0.113.10', output: '22/tcp open ssh', plain: new Blob() })
		const wrapper = await mountExecutions()

		expect(fetchExecutions).toHaveBeenCalledWith('T', { task_id: 'K' })
		expect(wrapper.text()).toContain('X-001 · Nmap 7.95')
		expect(wrapper.text()).toContain('203.0.113.10')
		expect(wrapper.find('pre').exists()).toBe(false)

		await wrapper.get('.execution-actions button').trigger('click')
		await flushPromises()
		const blocks = wrapper.findAll('pre')

		expect(openExecutionContent).toHaveBeenCalledWith('D1')
		expect(blocks).toHaveLength(2)
		// Taille d'affichage de 8 octets : commande et sortie sont tronquées, et l'écran le signale.
		expect(blocks[0]?.text()).toBe('nmap -sV')
		expect(blocks[1]?.text()).toBe('22/tcp o')
		expect(wrapper.text()).toContain('Sortie tronquée')
		wrapper.unmount()
	})

	it('déclare l’exécution puis chiffre son contenu, liée à la tâche', async () => {
		vi.mocked(fetchExecutions).mockResolvedValue({ executions: [], displayLimit: 8 })
		vi.mocked(createExecution).mockResolvedValue(execution({ content: null }))
		vi.mocked(saveExecutionContent).mockResolvedValue()
		const wrapper = await mountExecutions()

		await wrapper.get('button').trigger('click')
		await flushPromises()
		await wrapper.get('#exec-outil').setValue('O1')
		await wrapper.get('#exec-commande').setValue('nmap -sV 203.0.113.10')
		await wrapper.get('#exec-sortie').setValue('22/tcp open ssh')

		expect((wrapper.get('#exec-version').element as HTMLInputElement).value).toBe('7.95')
		expect((wrapper.get('#exec-langage-commande').element as HTMLSelectElement).value).toBe('bash')

		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(createExecution).toHaveBeenCalledWith('T', expect.objectContaining({ tool_id: 'O1', tool_version: '7.95', phase_id: 'P1', task_ids: ['K'], command_language: 'bash' }))
		expect(saveExecutionContent).toHaveBeenCalledWith(expect.objectContaining({ id: 'E1' }), 'T', { command: 'nmap -sV 203.0.113.10', output: '22/tcp open ssh' })
		expect(deleteExecution).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('retire l’exécution si son contenu n’a pas pu être déposé', async () => {
		vi.mocked(fetchExecutions).mockResolvedValue({ executions: [], displayLimit: 8 })
		vi.mocked(createExecution).mockResolvedValue(execution({ content: null }))
		vi.mocked(saveExecutionContent).mockRejectedValue(new Error('chiffrement'))
		const wrapper = await mountExecutions()

		await wrapper.get('button').trigger('click')
		await flushPromises()
		await wrapper.get('#exec-outil').setValue('O1')
		await wrapper.get('#exec-sortie').setValue('sortie')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(deleteExecution).toHaveBeenCalledWith('E1')
		expect(wrapper.get('[role="alert"]').text()).toContain('n’a pas pu être enregistrée')
		wrapper.unmount()
	})

	it('ouvre la modification sous l’exécution, une fois l’import refermé', async () => {
		vi.mocked(fetchExecutions).mockResolvedValue({ executions: [execution(), execution({ id: 'E2', reference: 'X-002' })], displayLimit: 8 })
		vi.mocked(openExecutionContent).mockResolvedValue({ command: null, output: '22/tcp open ssh', plain: new Blob() })
		const wrapper = await mountExecutions()
		await wrapper.findAll('button').find((button) => button.text() === fr.nmap.open)!.trigger('click')
		expect(wrapper.find('#exec-nmap-fichier').exists()).toBe(true)

		// Un import ouvert n'est pas abandonné par « Modifier » : son résultat se perdrait.
		const first = wrapper.findAll('article')[0]!
		const edit = first.findAll('button').find((button) => button.text().startsWith(fr.executions.edit))!
		expect(edit.attributes('disabled')).toBeDefined()
		await wrapper.findAll('button').find((button) => button.text() === fr.common.cancel)!.trigger('click')
		expect(wrapper.find('#exec-nmap-fichier').exists()).toBe(false)

		await edit.trigger('click')
		await flushPromises()
		expect(wrapper.findAll('form')).toHaveLength(1)
		expect(first.element.nextElementSibling).toBe(wrapper.get('form').element)
		expect((wrapper.get('#exec-sortie').element as HTMLTextAreaElement).value).toBe('22/tcp open ssh')

		await wrapper.findAll('button').find((button) => button.text() === fr.common.cancel)!.trigger('click')
		expect(wrapper.find('form').exists()).toBe(false)
		wrapper.unmount()
	})

	it('se masque pour le client final', async () => {
		vi.mocked(fetchTools).mockRejectedValue(new ApiError(403, 'forbidden', 'Interdit'))
		vi.mocked(fetchExecutions).mockRejectedValue(new ApiError(403, 'forbidden', 'Interdit'))
		const wrapper = await mountExecutions()

		expect(wrapper.find('section').exists()).toBe(false)
		wrapper.unmount()
	})
})
