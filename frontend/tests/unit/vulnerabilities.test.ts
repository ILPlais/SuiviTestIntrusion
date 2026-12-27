/**
 * Vulnérabilités (vulnerabilites-3 à 5) : saisie des identifiants CVE et CWE
 * (séparateurs souples, majuscules, sans doublon ni élément vide) ; fiche lue
 * d'abord, cotation comprise, avec ou sans droit de modification ; formulaires
 * ouverts à la demande, refermés après l'enregistrement et gardés après un refus.
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError, getJson, patchJson } from '../../src/api/client'
import { parseIdentifiers, type Vulnerability } from '../../src/api/vulnerabilities'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'
import VulnerabilitiesView from '../../src/views/VulnerabilitiesView.vue'
import VulnerabilityView from '../../src/views/VulnerabilityView.vue'

vi.mock('../../src/api/client', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/client')>(),
	getJson: vi.fn(),
	patchJson: vi.fn(),
}))

/** Fiche cotée, vue par un membre de l'équipe. */
const VULNERABILITY: Vulnerability = {
	id: 'V1',
	test_id: 'T',
	reference: 'V-001',
	title: 'Exécution de code à distance',
	description: 'Version **4.2.1** vulnérable.',
	phase: { id: 'P1', code: 'exploitation', name: null },
	cve_ids: ['CVE-2026-0042'],
	cwe_ids: [],
	cvss_version: '3.1',
	cvss_vector: 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H',
	cvss_score: 9.8,
	severity: 'critical',
	business_impact: { operational: 3, legal: 0, financial: 0, reputation: 0 },
	scope_objects: [{ id: 'S1', type: 'service', label: '443/tcp https' }],
	remediation: {
		status: 'todo',
		priority: 'P1',
		suggested_priority: 'P1',
		priority_overridden: false,
		recommendations: null,
		resources: [],
		retest_result: null,
		verified_at: null,
		verified_by: null,
		can_edit: true,
		can_prioritize: true,
		can_declare_fixed: true,
	},
	created_by: 'Alice Durand',
	created_at: '2026-12-21T08:00:00Z',
	updated_at: '2026-12-21T08:00:00Z',
	can_manage: true,
}

/**
 * Simule l'API : la fiche, son test, un service et sa machine ; les autres
 * lectures (exécutions, commentaires, historique) sont refusées, leurs sections
 * restent masquées.
 *
 * @param vulnerability Fiche servie.
 * @returns Les extensions à fournir à l'écran monté.
 */
function serve(vulnerability: Vulnerability) {
	const answers: Record<string, unknown> = {
		'/vulnerabilities/V1': { data: vulnerability },
		'/tests/T': { data: { id: 'T', phases: [{ id: 'P1', code: 'exploitation', name: null, position: 3, active: true }], can_manage_scope: true, can_upload_documents: true } },
		'/tests/T/scope-objects': { data: [{ id: 'H1', type: 'host', parent_id: null, label: 'srv-web01', included: true }, { id: 'S1', type: 'service', parent_id: 'H1', label: '443/tcp https', included: true }], meta: { last_page: 1 } },
		'/tests/T/vulnerabilities': { data: [], meta: { last_page: 1 } },
	}
	vi.mocked(getJson).mockImplementation((async (path: string): Promise<unknown> => {
		const answer = answers[path.split('?')[0] ?? '']
		if (answer === undefined) {
			throw new ApiError(403, 'forbidden', 'Interdit')
		}

		return answer
	}) as typeof getJson)
	const router = createRouter({
		history: createMemoryHistory(),
		routes: [
			{ path: '/tests/:id/vulnerabilites', name: 'test-vulnerabilities', component: { template: '<p />' } },
			{ path: '/tests/:id/vulnerabilites/:vulnerabilityId', name: 'vulnerability', component: { template: '<p />' } },
		],
	})

	return { plugins: [i18n, router, createPinia()] }
}

/**
 * Monte la fiche, une fois chargée.
 *
 * @param vulnerability Fiche servie par l'API simulée.
 * @returns L'écran monté.
 */
async function openSheet(vulnerability: Vulnerability): Promise<VueWrapper> {
	const wrapper = mount(VulnerabilityView, { props: { id: 'T', vulnerabilityId: 'V1' }, global: serve(vulnerability) })
	await flushPromises()

	return wrapper
}

/**
 * Boutons et onglets portant un texte.
 *
 * @param wrapper Écran monté.
 * @param text Texte cherché.
 * @returns Les boutons trouvés.
 */
function buttons(wrapper: VueWrapper, text: string) {
	return wrapper.findAll('button').filter((candidate) => candidate.text() === text)
}

describe('parseIdentifiers', () => {
	it('découpe sur les virgules, points-virgules et espaces', () => {
		expect(parseIdentifiers('CVE-2026-0042, cve-2025-1234;CVE-2024-9999  CVE-2026-0042')).toEqual([
			'CVE-2026-0042', 'CVE-2025-1234', 'CVE-2024-9999',
		])
	})

	it('renvoie une liste vide pour une saisie vide', () => {
		expect(parseIdentifiers('  ,  ')).toEqual([])
	})
})

describe('fiche d’une vulnérabilité', () => {
	beforeEach(() => vi.clearAllMocks())

	it('se lit sans droit de modification, cotation comprise', async () => {
		const wrapper = await openSheet({ ...VULNERABILITY, can_manage: false })
		expect(wrapper.get('.markdown strong').text()).toBe('4.2.1')
		// Le service porte le nom de sa machine.
		expect(wrapper.get('dl').text()).toContain('srv-web01')

		await buttons(wrapper, fr.vulnerabilities.tabs.rating)[0]!.trigger('click')
		expect(wrapper.get('.kpi-value').text()).toBe('9,8')
		expect(wrapper.text()).toContain(fr.vulnerabilities.metrics.AV)
		expect(wrapper.text()).toContain(VULNERABILITY.cvss_vector)
		expect(wrapper.text()).toContain(fr.vulnerabilities.levels.operational[3])
		expect(wrapper.find('form').exists()).toBe(false)
		expect(buttons(wrapper, fr.vulnerabilities.edit)).toHaveLength(0)
		expect(buttons(wrapper, fr.vulnerabilities.delete)).toHaveLength(0)
	})

	it('s’ouvre à la modification, s’annule, garde la saisie refusée et se referme enregistrée', async () => {
		const wrapper = await openSheet(VULNERABILITY)
		expect(wrapper.find('#fiche-titre').exists()).toBe(false)

		await buttons(wrapper, fr.vulnerabilities.edit)[0]!.trigger('click')
		await wrapper.get('#fiche-titre').setValue('Brouillon')
		await buttons(wrapper, fr.common.cancel)[0]!.trigger('click')
		expect(wrapper.find('#fiche-titre').exists()).toBe(false)

		await buttons(wrapper, fr.vulnerabilities.edit)[0]!.trigger('click')
		expect((wrapper.get('#fiche-titre').element as HTMLInputElement).value).toBe(VULNERABILITY.title)
		await wrapper.get('#fiche-titre').setValue('Injection de commandes')
		vi.mocked(patchJson).mockRejectedValueOnce(new ApiError(422, 'validation_failed', 'Refus', { title: ['Titre refusé'] }))
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(wrapper.get('form [role=alert]').text()).toBe('Titre refusé')
		expect((wrapper.get('#fiche-titre').element as HTMLInputElement).value).toBe('Injection de commandes')

		vi.mocked(patchJson).mockResolvedValueOnce({ data: { ...VULNERABILITY, title: 'Injection de commandes' } })
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.get('h3').text()).toBe('V-001 — Injection de commandes')
	})

	it('montre la remédiation avant de la modifier', async () => {
		const wrapper = await openSheet(VULNERABILITY)
		await buttons(wrapper, fr.vulnerabilities.tabs.remediation)[0]!.trigger('click')
		expect(wrapper.text()).toContain(fr.vulnerabilities.remediation.priorities.P1)
		expect(wrapper.find('#remediation-statut').exists()).toBe(false)

		await buttons(wrapper, fr.vulnerabilities.remediation.edit)[0]!.trigger('click')
		expect((wrapper.get('#remediation-statut').element as HTMLSelectElement).value).toBe('todo')
	})
})

describe('liste des vulnérabilités', () => {
	it('ouvre la création à la demande, l’exploitation proposée', async () => {
		const wrapper = mount(VulnerabilitiesView, { props: { id: 'T' }, global: serve(VULNERABILITY) })
		await flushPromises()
		expect(wrapper.find('form').exists()).toBe(false)

		await buttons(wrapper, fr.vulnerabilities.add)[0]!.trigger('click')
		expect((wrapper.get('#vulnerabilite-phase').element as HTMLSelectElement).value).toBe('P1')
		await buttons(wrapper, fr.common.cancel)[0]!.trigger('click')
		expect(wrapper.find('form').exists()).toBe(false)
	})
})
