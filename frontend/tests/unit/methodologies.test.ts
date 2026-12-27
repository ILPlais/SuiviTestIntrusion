/**
 * Méthodologies d'un test (engagement-6, 11.13) : alerte sur une méthodologie
 * qui n'est plus maintenue, à la sélection comme une fois déclarée ;
 * entrée du catalogue proposée une seule fois, « Autre » toujours ;
 * correspondance des phases affichée par phase interne ; déclaration et
 * modification ouvertes à la demande, une seule à la fois.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Phase } from '../../src/api/penetrationTests'
import {
	declareMethodology,
	fetchMethodologies,
	fetchMethodologyCatalog,
	needsMaintenanceWarning,
	type CatalogMethodology,
	type TestMethodology,
} from '../../src/api/methodologies'
import TestMethodologies from '../../src/components/TestMethodologies.vue'
import { i18n } from '../../src/i18n'

vi.mock('../../src/api/methodologies', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/methodologies')>(),
	fetchMethodologyCatalog: vi.fn(),
	fetchMethodologies: vi.fn(),
	declareMethodology: vi.fn(),
	updateMethodology: vi.fn(),
	removeMethodology: vi.fn(),
}))

/** Catalogue réduit : une méthodologie active, une non maintenue, « Autre ». */
const CATALOG: CatalogMethodology[] = [
	{ code: 'ptes', name: 'PTES', version: 'v1.1', published: null, url: 'http://www.pentest-standard.org/', maintenance: 'unmaintained', phase_mapping: { enumeration: 'Vulnerability Analysis' } },
	{ code: 'owasp_wstg', name: 'OWASP WSTG', version: 'v4.2', published: '2020-12', url: 'https://owasp.org/', maintenance: 'active', phase_mapping: {} },
	{ code: 'other', name: 'Autre', version: null, published: null, url: null, maintenance: null, phase_mapping: {} },
]

/** Phases du test, dans le désordre. */
const PHASES: Phase[] = [
	{ id: 'P2', code: 'enumeration', position: 2 },
	{ id: 'P1', code: 'reconnaissance', position: 1 },
]

/**
 * Méthodologie déclarée pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Une méthodologie complète.
 */
function declared(fields: Partial<TestMethodology>): TestMethodology {
	return {
		id: 'M1',
		test_id: 'T',
		code: 'owasp_wstg',
		name: 'OWASP WSTG',
		version: 'v4.2',
		published: '2020-12',
		url: 'https://owasp.org/',
		maintenance: 'active',
		phase_mapping: {},
		created_at: '2026-12-15T08:00:00Z',
		updated_at: '2026-12-15T08:00:00Z',
		can_manage: true,
		...fields,
	}
}

/**
 * Monte le composant pour un membre de l'équipe du test.
 *
 * @param canManage Vrai pour un membre de l'équipe.
 * @returns Le composant monté, une fois les chargements terminés.
 */
async function mountMethodologies(canManage = true) {
	const wrapper = mount(TestMethodologies, {
		props: { testId: 'T', phases: PHASES, canManage },
		global: { plugins: [i18n] },
	})
	await flushPromises()

	return wrapper
}

/**
 * Monte le composant et ouvre la déclaration, fermée au départ.
 *
 * @returns Le composant monté, déclaration ouverte.
 */
async function mountDeclaring() {
	const wrapper = await mountMethodologies()
	expect(wrapper.find('form').exists()).toBe(false)
	await wrapper.get('button[aria-expanded]').trigger('click')

	return wrapper
}

describe('needsMaintenanceWarning', () => {
	it('signale une méthodologie non maintenue ou non révisée, pas une active ni « Autre »', () => {
		expect(needsMaintenanceWarning({ maintenance: 'unmaintained' })).toBe(true)
		expect(needsMaintenanceWarning({ maintenance: 'not_revised' })).toBe(true)
		expect(needsMaintenanceWarning({ maintenance: 'active' })).toBe(false)
		expect(needsMaintenanceWarning({ maintenance: null })).toBe(false)
	})
})

describe('TestMethodologies', () => {
	beforeEach(() => {
		vi.mocked(fetchMethodologyCatalog).mockResolvedValue(CATALOG)
		vi.mocked(fetchMethodologies).mockResolvedValue([])
		vi.mocked(declareMethodology).mockReset()
	})

	it('alerte dès la sélection d\'une méthodologie qui n\'est plus maintenue', async () => {
		const wrapper = await mountDeclaring()

		await wrapper.find('#methodologie-choix').setValue('ptes')

		const alert = wrapper.find('[role="alert"]')
		expect(alert.exists()).toBe(true)
		expect(alert.text()).toContain('PTES n’est plus maintenue')

		await wrapper.find('#methodologie-choix').setValue('owasp_wstg')
		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
	})

	it('garde l\'avertissement tant qu\'une méthodologie non maintenue est déclarée', async () => {
		vi.mocked(fetchMethodologies).mockResolvedValue([
			declared({ id: 'M2', code: 'ptes', name: 'PTES', version: 'v1.1', published: null, maintenance: 'unmaintained', phase_mapping: { P2: 'Vulnerability Analysis' } }),
		])
		const wrapper = await mountMethodologies(false)

		expect(wrapper.find('.warn').text()).toContain('PTES n’est plus maintenue')
		expect(wrapper.find('tbody .tag-red').text()).toBe('plus maintenue')
		expect(wrapper.find('tbody ul').text()).toBe('Énumération → Vulnerability Analysis')
		// Lecture seule : ni formulaire ni bouton.
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.find('button').exists()).toBe(false)
	})

	it('ne propose plus une entrée déjà déclarée, mais toujours « Autre »', async () => {
		vi.mocked(fetchMethodologies).mockResolvedValue([declared({})])
		const wrapper = await mountDeclaring()

		const codes = wrapper.findAll('#methodologie-choix option').map((option) => option.attributes('value'))
		expect(codes).toEqual(['', 'ptes', 'other'])
	})

	it('demande un nom pour « Autre » et envoie la version et la date saisies', async () => {
		vi.mocked(declareMethodology).mockResolvedValue(declared({ id: 'M3', code: 'other', name: 'TIBER-EU', maintenance: null }))
		const wrapper = await mountDeclaring()

		await wrapper.find('#methodologie-choix').setValue('other')
		expect(wrapper.find('#methodologie-autre-nom').attributes('required')).toBeDefined()
		await wrapper.find('#methodologie-autre-nom').setValue(' TIBER-EU ')
		await wrapper.find('#methodologie-autre-version').setValue('2025')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(declareMethodology).toHaveBeenCalledWith('T', { code: 'other', name: 'TIBER-EU', version: '2025', published: null })
		expect(wrapper.find('form').exists()).toBe(false)
	})

	it('n\'ouvre qu\'un formulaire à la fois ; « Annuler » le referme et oublie la saisie', async () => {
		vi.mocked(fetchMethodologies).mockResolvedValue([declared({})])
		const wrapper = await mountDeclaring()
		await wrapper.get('#methodologie-choix').setValue('ptes')

		// Seul le tableau des méthodologies a des boutons dans ses lignes.
		await wrapper.get('tbody button').trigger('click')
		expect(wrapper.findAll('form')).toHaveLength(1)
		expect(wrapper.find('#methodologie-choix').exists()).toBe(false)

		await wrapper.get('form button[type="button"]').trigger('click')
		expect(wrapper.find('form').exists()).toBe(false)
		await wrapper.get('button[aria-expanded]').trigger('click')
		expect((wrapper.get('#methodologie-choix').element as HTMLSelectElement).value).toBe('')
	})

	it('présente la correspondance à modifier phase par phase, dans l\'ordre des phases', async () => {
		vi.mocked(fetchMethodologies).mockResolvedValue([declared({ phase_mapping: { P1: 'Information Gathering' } })])
		const wrapper = await mountMethodologies()

		await wrapper.find('tbody button').trigger('click')

		const labels = wrapper.findAll('form label[for^="correspondance-"]').map((label) => label.text())
		expect(labels).toEqual(['Reconnaissance', 'Énumération'])
		expect((wrapper.find('#correspondance-P1').element as HTMLInputElement).value).toBe('Information Gathering')
		expect((wrapper.find('#correspondance-P2').element as HTMLInputElement).value).toBe('')
	})
})
