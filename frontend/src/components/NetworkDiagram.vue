<!--
	Diagramme du réseau d'un test (engagement-6, 11.07, maquette 04 de 15.01) :
	le diagramme d'abord, puis, à la demande, l'éditeur de sa source Mermaid,
	avec génération initiale depuis les machines du périmètre, aperçu et
	enregistrement.

	- L'équipe du test modifie ; les autres membres de l'organisation lisent
	  le diagramme enregistré.
	- L'éditeur s'ouvre sous le diagramme par « Modifier la source », ou, sans
	  diagramme, par « Générer depuis le périmètre » et « Saisir la source » ;
	  il se referme après l'enregistrement.
	- Le cadre montre la source enregistrée, puis celle de l'éditeur à la
	  demande (« Aperçu ») : pas de rendu à chaque frappe.
	- Le rendu est strict et assaini (render/MermaidView.vue, 13.04) ; une
	  source invalide est signalée par le message de Mermaid, en texte.
-->
<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { DIAGRAM_MAX_LENGTH, fetchNetworkDiagram, saveNetworkDiagram } from '../api/diagram'
import type { ScopeObject } from '../api/scope'
import MermaidView from '../render/MermaidView.vue'
import { vFocusFirst } from '../utils/focusFirst'
import { generateNetworkDiagram } from '../utils/networkDiagram'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Objets du périmètre, base de la génération initiale. */
	objects: readonly ScopeObject[]
}>()

const { t } = useI18n()

const saved = ref<string | null>(null)
const draft = ref('')
const preview = ref('')
const canManage = ref(false)
/** Vrai quand l'éditeur de la source est ouvert. */
const editing = ref(false)
/** Cadre du diagramme, ramené à l'écran par l'aperçu. */
const figure = useTemplateRef<HTMLElement>('figure')
const loading = ref(true)
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)
const renderError = ref<string | null>(null)

/** Vrai si l'éditeur contient des modifications non enregistrées. */
const dirty = computed(() => draft.value !== (saved.value ?? ''))

/** Vrai si le périmètre déclare au moins une machine. */
const hasHosts = computed(() => props.objects.some((object) => object.type === 'host'))

/**
 * Charge le diagramme enregistré.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	loading.value = true
	error.value = null
	try {
		const diagram = await fetchNetworkDiagram(testId)
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			saved.value = diagram.source
			draft.value = diagram.source ?? ''
			preview.value = diagram.source ?? ''
			canManage.value = diagram.can_manage
		}
	} catch {
		error.value = t('auth.unexpected')
	} finally {
		loading.value = false
	}
}

/** Ouvre l'éditeur sur la source tirée du périmètre, après confirmation si elle écrase une saisie. */
function generate(): void {
	if (draft.value.trim() !== '' && !globalThis.confirm(t('diagram.confirmGenerate'))) {
		return
	}

	draft.value = generateNetworkDiagram(props.objects, {
		comment: t('diagram.generatedComment'),
		internet: t('diagram.internet'),
		excluded: t('diagram.excluded'),
	})
	preview.value = draft.value
	editing.value = true
	message.value = t('diagram.generated')
}

/** Affiche l'aperçu de la source en cours de saisie, au-dessus de l'éditeur. */
function showPreview(): void {
	preview.value = draft.value
	figure.value?.scrollIntoView?.({ block: 'nearest' })
}

/** Referme l'éditeur et revient au diagramme enregistré, après confirmation si la source a changé. */
function cancel(): void {
	if (dirty.value && !globalThis.confirm(t('diagram.confirmDiscard'))) {
		return
	}

	editing.value = false
	draft.value = saved.value ?? ''
	preview.value = draft.value
	message.value = null
	error.value = null
}

/** Enregistre la source, puis referme l'éditeur ; une source vide efface le diagramme. */
async function save(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		const diagram = await saveNetworkDiagram(props.testId, draft.value)
		saved.value = diagram.source
		draft.value = diagram.source ?? ''
		preview.value = draft.value
		editing.value = false
		message.value = diagram.source === null ? t('diagram.cleared') : t('common.saved')
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

/**
 * Retient le résultat du rendu de l'aperçu.
 *
 * @param failure Message de Mermaid, ou null si le diagramme s'affiche.
 */
function rendered(failure: string | null): void {
	renderError.value = failure
}

watch(() => props.testId, (testId) => {
	message.value = null
	renderError.value = null
	editing.value = false
	void load(testId)
}, { immediate: true })

watch(preview, (source) => {
	if (source.trim() === '') {
		renderError.value = null
	}
})
</script>

<template>
	<LoadingThrobber
		v-if="loading"
		:label="t('common.loading')"
	/>
	<template v-else>
		<p
			v-if="error && !editing"
			role="alert"
		>
			{{ error }}
		</p>
		<p
			v-if="message"
			role="status"
		>
			{{ message }}
		</p>

		<section
			ref="figure"
			class="panel"
			aria-labelledby="diagramme-apercu"
		>
			<h3
				id="diagramme-apercu"
				class="panel-title"
			>
				{{ t('diagram.heading') }}
			</h3>
			<p v-if="preview.trim() === ''">
				{{ canManage ? t('diagram.emptyManage') : t('diagram.empty') }}
			</p>
			<template v-else>
				<p
					v-if="renderError"
					role="alert"
				>
					{{ t('diagram.invalid', { error: renderError }) }}
				</p>
				<MermaidView
					:source="preview"
					:label="t('diagram.heading')"
					@rendered="rendered"
				/>
			</template>
			<div
				v-if="canManage && !editing"
				class="toolbar"
			>
				<button
					v-if="saved === null"
					type="button"
					:disabled="!hasHosts"
					:title="hasHosts ? undefined : t('diagram.noHost')"
					@click="generate"
				>
					<ActionIcon name="refresh" />{{ t('diagram.generate') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="editing = true"
				>
					<ActionIcon name="edit" />{{ saved === null ? t('diagram.write') : t('diagram.edit') }}
				</button>
				<small v-if="saved === null && !hasHosts">{{ t('diagram.noHost') }}</small>
			</div>
		</section>

		<form
			v-if="canManage && editing"
			v-focus-first
			class="panel"
			@submit.prevent="save"
		>
			<h3 class="panel-title">
				{{ t('diagram.source') }}
			</h3>
			<p class="note">
				{{ t('diagram.help') }}
			</p>
			<label for="diagramme-source">{{ t('diagram.sourceLabel') }}</label>
			<textarea
				id="diagramme-source"
				v-model="draft"
				class="diagram-source"
				rows="14"
				spellcheck="false"
				:maxlength="DIAGRAM_MAX_LENGTH"
			/>
			<p
				v-if="error"
				role="alert"
			>
				{{ error }}
			</p>
			<p v-if="dirty">
				<small>{{ t('diagram.unsaved') }}</small>
			</p>
			<div class="toolbar actions">
				<button
					type="submit"
					:disabled="busy || !dirty"
				>
					<ActionIcon
						name="save"
						:busy="busy"
					/>{{ t('common.save') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="cancel"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
				<span class="spacer" />
				<button
					type="button"
					class="quiet"
					@click="showPreview"
				>
					<ActionIcon name="preview" />{{ t('diagram.preview') }}
				</button>
				<button
					type="button"
					class="quiet"
					:disabled="!hasHosts"
					:title="hasHosts ? undefined : t('diagram.noHost')"
					@click="generate"
				>
					<ActionIcon name="refresh" />{{ t('diagram.generate') }}
				</button>
			</div>
		</form>
	</template>
</template>

<style scoped>
/* Longues lignes de la source : toute la largeur du cadre. */
.diagram-source,
.actions {
	width: 100%;
}
</style>
