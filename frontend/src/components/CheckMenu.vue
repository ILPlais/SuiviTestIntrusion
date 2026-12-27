<!--
	Menu déroulant à choix multiple : fermé, il tient sur une ligne et montre ce
	qui est choisi ; ouvert, il liste des cases à cocher, par groupe. Remplace
	les `select multiple` (il fallait y maintenir Ctrl) et les longs pavés de cases.

	- Clavier : Entrée ou Espace ouvre et coche, Tab parcourt les cases, Échap referme et
	  rend la main au bouton ; le menu se ferme aussi quand on clique ou passe ailleurs.
	- Au-delà de FILTER_FROM choix, un champ filtre la liste.
	- Une valeur « exclusive » (« Tout le test ») remplace les autres, et s'efface
	  dès qu'un choix plus précis est fait.
-->
<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { groupOptions, summarize, toggleOption, type CheckOption } from '../utils/checkMenu'

/** Nombre de choix à partir duquel un filtre est proposé. */
const FILTER_FROM = 10

const props = defineProps<{
	/** Identifiant HTML du bouton, unique dans la page. */
	id: string
	/** Libellé du champ. */
	label: string
	/** Choix proposés, dans l'ordre d'affichage. */
	options: CheckOption[]
	/** Texte montré quand rien n'est choisi. */
	placeholder?: string
	/** Valeur qui exclut toutes les autres. */
	exclusive?: string
	/** Vrai pour bloquer la saisie. */
	disabled?: boolean
}>()

/** Valeurs choisies. */
const model = defineModel<string[]>({ default: () => [] })

const { t } = useI18n()
const open = ref(false)
const filter = ref('')
const root = useTemplateRef<HTMLElement>('root')
const button = useTemplateRef<HTMLButtonElement>('button')

const summary = computed(() => summarize(props.options, model.value))
const groups = computed(() => groupOptions(props.options, filter.value))

/**
 * Coche ou décoche un choix.
 *
 * @param value Valeur du choix.
 */
function toggle(value: string): void {
	model.value = toggleOption(model.value, value, props.exclusive)
}

/**
 * Entrée sur une case la coche, au lieu d'envoyer le formulaire autour du menu.
 *
 * @param event Touche pressée dans la liste.
 */
function onEnter(event: KeyboardEvent): void {
	if (event.target instanceof HTMLInputElement && event.target.type === 'checkbox') {
		event.target.click()
	}
}

/** Referme le menu et rend le focus au bouton. */
function close(): void {
	open.value = false
	button.value?.focus()
}

/**
 * Referme le menu quand le clic tombe ailleurs dans la page.
 *
 * @param event Appui de la souris ou du doigt.
 */
function onPointerDown(event: PointerEvent): void {
	if (event.target instanceof Node && root.value?.contains(event.target) === false) {
		open.value = false
	}
}

/**
 * Referme le menu quand le focus passe à un autre champ. Un focus perdu sans
 * destination (clic dans le vide du menu) ne le ferme pas.
 *
 * @param event Perte du focus.
 */
function onFocusOut(event: FocusEvent): void {
	if (event.relatedTarget instanceof Node && root.value?.contains(event.relatedTarget) === false) {
		open.value = false
	}
}

watch(open, async (opened) => {
	if (!opened) {
		document.removeEventListener('pointerdown', onPointerDown)
		return
	}
	filter.value = ''
	document.addEventListener('pointerdown', onPointerDown)
	await nextTick()
	root.value?.querySelector<HTMLInputElement>('.check-menu-list input')?.focus()
})

onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointerDown))
</script>

<template>
	<div
		ref="root"
		class="check-menu"
		@focusout="onFocusOut"
		@keydown.esc.stop="close"
	>
		<span
			:id="`${id}-libelle`"
			class="check-menu-label"
		>{{ label }}</span>
		<button
			:id="id"
			ref="button"
			type="button"
			class="check-menu-button"
			:aria-expanded="open"
			:aria-controls="open ? `${id}-liste` : undefined"
			:aria-labelledby="`${id}-libelle ${id}`"
			:disabled="disabled"
			@click="open = !open"
		>
			<template v-if="summary.shown.length === 0">
				{{ placeholder ?? t('checkMenu.none') }}
			</template>
			<template v-else>
				{{ summary.hidden > 0 ? t('checkMenu.more', { shown: summary.shown.join(', '), count: summary.hidden }) : summary.shown.join(', ') }}
			</template>
		</button>
		<div
			v-if="open"
			:id="`${id}-liste`"
			class="check-menu-list"
			role="group"
			:aria-labelledby="`${id}-libelle`"
			@keydown.enter.prevent="onEnter"
		>
			<input
				v-if="options.length >= FILTER_FROM"
				v-model="filter"
				type="search"
				:aria-label="t('checkMenu.filter', { label })"
				:placeholder="t('checkMenu.filterHint')"
			>
			<template
				v-for="group in groups"
				:key="group.name"
			>
				<p
					v-if="group.name !== ''"
					class="check-menu-group"
				>
					{{ group.name }}
				</p>
				<label
					v-for="option in group.options"
					:key="option.value"
				>
					<input
						type="checkbox"
						:checked="model.includes(option.value)"
						@change="toggle(option.value)"
					>
					{{ option.label }}
				</label>
			</template>
			<p v-if="groups.length === 0">
				{{ options.length === 0 ? t('checkMenu.empty') : t('checkMenu.noMatch') }}
			</p>
		</div>
	</div>
</template>

<style scoped>
.check-menu {
	position: relative;
	width: 60ch;
	max-width: 100%;
	display: flex;
	flex-direction: column;
	gap: 0.15lh;
}

.check-menu-label {
	font-weight: var(--font-weight-bold);
}

/* Même allure qu'un select, dont il tient lieu : aplat du champ, chevron à droite. */
.check-menu-button {
	display: block;
	position: relative;
	width: 100%;
	height: auto;
	min-height: 24px;
	margin: 0;
	padding: 0 3ch 0 1ch;
	overflow: hidden;
	background: var(--background1);
	color: var(--foreground0);
	font-weight: normal;
	line-height: 24px;
	text-align: start;
	text-overflow: ellipsis;
	white-space: nowrap;
	cursor: pointer;
}

.check-menu-button::after {
	content: '';
	position: absolute;
	inset-block-start: 8px;
	inset-inline-end: 1ch;
	width: 6px;
	height: 6px;
	border: solid currentColor;
	border-width: 0 2px 2px 0;
	rotate: 45deg;
}

.check-menu-button[aria-expanded='true']::after {
	inset-block-start: 11px;
	rotate: 225deg;
}

/* La liste flotte au-dessus de la suite du formulaire, qui ne bouge pas. */
.check-menu-list {
	position: absolute;
	z-index: 10;
	inset-block-start: 100%;
	inset-inline: 0;
	max-height: 22lh;
	overflow-y: auto;
	padding: 0.5lh 1ch;
	background: var(--background0);
	border: 2px solid var(--foreground0);
	border-radius: 0 0 6px 6px;
}

.check-menu-list input[type='search'] {
	width: 100%;
	margin-block-end: 0.5lh;
}

.check-menu-list label {
	display: flex;
	align-items: center;
	gap: 1ch;
	min-height: 24px;
	padding: 0 1ch;
	font-weight: normal;
	cursor: pointer;
}

.check-menu-list label:hover,
.check-menu-list label:focus-within {
	background: var(--surface0);
	color: var(--foreground0);
}

.check-menu-group {
	margin-block-start: 0.5lh;
	font-weight: var(--font-weight-bold);
}

.check-menu-group:first-child {
	margin-block-start: 0;
}
</style>
