/**
 * Formulaires ouverts à la demande (v-focus-first) : le focus va au premier
 * champ, même précédé d'un bouton, puis revient au bouton d'ouverture recréé
 * à la fermeture, sauf s'il a été placé ailleurs entre-temps.
 */
import { mount } from '@vue/test-utils'
import { defineComponent, nextTick, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import { vFocusFirst } from '../../src/utils/focusFirst'

/** Écran minimal : le bouton d'ouverture disparaît tant que le formulaire est ouvert. */
const Screen = defineComponent({
	directives: { focusFirst: vFocusFirst },
	setup: () => ({ open: ref(false) }),
	template: `
		<button v-if="!open" id="ouvrir" type="button" @click="open = true">Ouvrir</button>
		<form v-if="open" v-focus-first>
			<button type="button">Aperçu</button>
			<textarea />
			<button id="annuler" type="button" @click="open = false">Annuler</button>
		</form>
		<input id="ailleurs">`,
})

describe('v-focus-first', () => {
	it('place le focus dans le premier champ et le rend au bouton d’ouverture', async () => {
		const wrapper = mount(Screen, { attachTo: document.body })
		await wrapper.get('#ouvrir').trigger('click')
		expect(document.activeElement).toBe(wrapper.get('textarea').element)

		wrapper.get<HTMLButtonElement>('#annuler').element.focus()
		await wrapper.get('#annuler').trigger('click')
		await nextTick()
		expect(document.activeElement).toBe(wrapper.get('#ouvrir').element)
		wrapper.unmount()
	})

	it('laisse le focus placé ailleurs', async () => {
		const wrapper = mount(Screen, { attachTo: document.body })
		await wrapper.get('#ouvrir').trigger('click')
		wrapper.get<HTMLInputElement>('#ailleurs').element.focus()
		await wrapper.get('#annuler').trigger('click')
		await nextTick()
		expect(document.activeElement).toBe(wrapper.get('#ailleurs').element)
		wrapper.unmount()
	})
})
