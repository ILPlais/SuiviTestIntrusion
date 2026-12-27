/**
 * Risque global (resultats-1) : barres en caractères proportionnelles au plus
 * grand compteur, au moins un bloc pour un compteur non nul ; cadre passé par
 * l'écran affiché avec le risque comme sans lui ; sévérités et priorités en couleur.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { textBar, type TestRisk } from '../../src/api/risk'
import RiskSummary from '../../src/components/RiskSummary.vue'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

describe('textBar', () => {
	it('remplit la barre au prorata du maximum', () => {
		expect(textBar(4, 4, 8)).toEqual({ filled: '████████', empty: '' })
		expect(textBar(2, 4, 8)).toEqual({ filled: '████', empty: '░░░░' })
	})

	it('garde un bloc visible pour un petit compteur non nul', () => {
		expect(textBar(1, 100, 8).filled).toBe('█')
	})

	it('laisse la barre vide pour zéro ou sans maximum', () => {
		expect(textBar(0, 4, 4)).toEqual({ filled: '', empty: '░░░░' })
		expect(textBar(0, 0, 4)).toEqual({ filled: '', empty: '░░░░' })
	})
})

/** Risque d'un test à deux vulnérabilités ouvertes, une critique et une mineure. */
const RISK: TestRisk = {
	max_score: 9.8,
	max_severity: 'critical',
	cvss_version: '3.1',
	weighted_average: 8.1,
	open_count: 2,
	total_count: 2,
	business_profile: { operational: 3, legal: 0, financial: 1, reputation: 2 },
	by_severity: { none: 0, minor: 1, important: 0, major: 0, critical: 1, unrated: 0 },
	by_phase: { reconnaissance: 1, exploitation: 1 },
	by_remediation_status: { todo: 2, in_progress: 0, fixed: 0, verified: 0 },
	by_priority: { P1: 1, P2: 0, P3: 0, P4: 1 },
}

describe('RiskSummary', () => {
	beforeEach(() => vi.unstubAllGlobals())

	/**
	 * Monte la synthèse avec la fiche du test, une fois l'API simulée lue.
	 *
	 * @param response Réponse de l'API au calcul du risque.
	 * @returns Le composant monté.
	 */
	async function mountSummary(response: Response) {
		vi.stubGlobal('fetch', vi.fn(async () => response))
		const wrapper = mount(RiskSummary, {
			props: { testId: 'T' },
			slots: { default: '<p>Fiche du test</p>' },
			global: { plugins: [i18n] },
		})
		await flushPromises()

		return wrapper
	}

	it('rappelle la sévérité et la priorité par la couleur, compteurs toujours écrits', async () => {
		const wrapper = await mountSummary(new Response(JSON.stringify({ data: RISK }), { status: 200 }))
		await vi.waitFor(() => expect(wrapper.find('.bar.level-critical').exists()).toBe(true))

		expect(wrapper.get('.bar.level-critical').attributes('aria-hidden')).toBe('true')
		expect(wrapper.findAll('.bars .tag').map((tag) => [tag.text(), tag.classes('tag-red')])).toEqual([['P1', true], ['P2', false], ['P3', false], ['P4', false]])
		expect(wrapper.text()).toContain('Fiche du test')
		expect(wrapper.text()).toContain(fr.risk.byPhase)
	})

	it('garde la fiche du test quand le risque ne peut pas être calculé', async () => {
		const wrapper = await mountSummary(new Response(JSON.stringify({ code: 'server_error', message: 'Erreur', details: {} }), { status: 500 }))
		await vi.waitFor(() => expect(wrapper.find('[role="alert"]').exists()).toBe(true))

		expect(wrapper.text()).toContain(fr.risk.unavailable)
		expect(wrapper.text()).toContain('Fiche du test')
		expect(wrapper.text()).not.toContain(fr.risk.byPhase)
	})
})
