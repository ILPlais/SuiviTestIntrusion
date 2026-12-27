/**
 * Menu déroulant à choix multiple : résumé des choix, groupes et filtre, valeur
 * exclusive (« Tout le test »), ouverture, fermeture et focus ; cibles d'un
 * test groupées par type et distinguées par leur machine.
 */
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { describe, expect, it } from 'vitest'
import { scopeOptions, type ScopeObject } from '../../src/api/scope'
import CheckMenu from '../../src/components/CheckMenu.vue'
import { i18n } from '../../src/i18n'
import { groupOptions, summarize, toggleOption, type CheckOption } from '../../src/utils/checkMenu'

const OPTIONS: CheckOption[] = [
	{ value: 'test', label: 'Tout le test' },
	{ value: 'p1', label: 'Énumération', short: 'Phase : Énumération', group: 'Phases' },
	{ value: 'v1', label: 'V-001 — Injection SQL', short: 'V-001', group: 'Vulnérabilités' },
	{ value: 'v2', label: 'V-002 — XSS', short: 'V-002', group: 'Vulnérabilités' },
]

describe('règles du menu', () => {
	it('résume les choix dans l’ordre de la liste et compte ceux qui ne tiennent pas', () => {
		expect(summarize(OPTIONS, ['v1', 'p1'])).toEqual({ shown: ['Phase : Énumération', 'V-001'], hidden: 0 })
		expect(summarize(OPTIONS, ['v2', 'v1', 'p1', 'test'])).toEqual({ shown: ['Tout le test', 'Phase : Énumération', 'V-001'], hidden: 1 })
	})

	it('regroupe et filtre sans tenir compte des accents ni de la casse', () => {
		expect(groupOptions(OPTIONS, '').map((group) => group.name)).toEqual(['', 'Phases', 'Vulnérabilités'])
		expect(groupOptions(OPTIONS, ' enumer ')).toEqual([{ name: 'Phases', options: [OPTIONS[1]] }])
		expect(groupOptions(OPTIONS, 'absent')).toEqual([])
	})

	it('efface la valeur exclusive quand un autre choix est fait, et inversement', () => {
		expect(toggleOption(['test'], 'v1', 'test')).toEqual(['v1'])
		expect(toggleOption(['v1', 'p1'], 'test', 'test')).toEqual(['test'])
		expect(toggleOption(['v1', 'v2'], 'v1', 'test')).toEqual(['v2'])
	})
})

describe('CheckMenu', () => {
	/**
	 * Monte le menu, attaché à la page pour suivre le focus.
	 *
	 * @param selected Valeurs choisies au départ.
	 * @returns Le composant monté.
	 */
	function mountMenu(selected: string[]) {
		return mount(CheckMenu, {
			attachTo: document.body,
			props: { id: 'liens', label: 'Lié à', options: OPTIONS, exclusive: 'test', modelValue: selected },
			global: { plugins: [i18n] },
		})
	}

	it('montre le choix fermé, puis coche une vulnérabilité à la place de « Tout le test »', async () => {
		const wrapper = mountMenu(['test'])
		const button = wrapper.get('#liens')

		expect(button.text()).toBe('Tout le test')
		expect(button.attributes('aria-expanded')).toBe('false')
		expect(wrapper.find('[role=group]').exists()).toBe(false)

		await button.trigger('click')
		await nextTick()
		expect(document.activeElement).toBe(wrapper.get('[role=group] input').element)
		await wrapper.findAll('input[type=checkbox]')[2]!.setValue(true)
		expect(wrapper.emitted('update:modelValue')).toEqual([[['v1']]])
		wrapper.unmount()
	})

	it('se referme par Échap en rendant le focus, ou par un clic ailleurs', async () => {
		const wrapper = mountMenu([])
		await wrapper.get('#liens').trigger('click')
		await wrapper.get('[role=group]').trigger('keydown', { key: 'Escape' })
		expect(wrapper.find('[role=group]').exists()).toBe(false)
		expect(document.activeElement).toBe(wrapper.get('#liens').element)

		await wrapper.get('#liens').trigger('click')
		document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
		await nextTick()
		expect(wrapper.find('[role=group]').exists()).toBe(false)
		wrapper.unmount()
	})
})

describe('scopeOptions', () => {
	/**
	 * Objet du périmètre pour les tests.
	 *
	 * @param id Identifiant.
	 * @param type Type d'objet.
	 * @param label Libellé.
	 * @param parent Machine qui le porte, ou null.
	 * @param included Inclus dans le périmètre.
	 * @returns L'objet.
	 */
	function object(id: string, type: ScopeObject['type'], label: string, parent: string | null = null, included = true): ScopeObject {
		return { id, test_id: 'T', type, parent_id: parent, label, included, comment: null, constraints: null, created_at: '', updated_at: '', can_manage: true }
	}

	it('groupe par type, nomme la machine d’un service et signale un objet exclu', () => {
		const options = scopeOptions([
			object('S1', 'service', '443/tcp https', 'H1'),
			object('H1', 'host', 'srv-web01'),
			object('H2', 'host', 'srv-paiement', null, false),
		], (key, values) => values === undefined ? key : i18n.global.t(key, values))

		expect(options.map((option) => [option.group, option.label])).toEqual([
			['scope.optionGroups.host', 'srv-web01'],
			['scope.optionGroups.host', 'srv-paiement — exclu du périmètre'],
			['scope.optionGroups.service', '443/tcp https (srv-web01)'],
		])
	})
})
