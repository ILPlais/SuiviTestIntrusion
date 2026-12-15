<!--
	Diagramme du réseau d'un test (engagement-6, 11.07, maquette 04 de 15.01) :
	éditeur de la source Mermaid, génération initiale depuis les machines du
	périmètre, aperçu et enregistrement.

	- L'équipe du test modifie ; les autres membres de l'organisation lisent
	  le diagramme enregistré.
	- L'aperçu montre la source enregistrée, puis celle de l'éditeur à la
	  demande : pas de rendu à chaque frappe.
	- Le rendu est strict et assaini (render/MermaidView.vue, 13.04) ; une
	  source invalide est signalée par le message de Mermaid, en texte.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { DIAGRAM_MAX_LENGTH, fetchNetworkDiagram, saveNetworkDiagram } from '../api/diagram'
import type { ScopeObject } from '../api/scope'
import MermaidView from '../render/MermaidView.vue'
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

/** Remplace la source par celle tirée du périmètre, après confirmation si elle écrase une saisie. */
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
	message.value = t('diagram.generated')
}

/** Affiche l'aperçu de la source en cours de saisie. */
function showPreview(): void {
	preview.value = draft.value
}

/** Enregistre la source ; une source vide efface le diagramme. */
async function save(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		const diagram = await saveNetworkDiagram(props.testId, draft.value)
		saved.value = diagram.source
		draft.value = diagram.source ?? ''
		preview.value = draft.value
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
			v-if="error"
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

		<form
			v-if="canManage"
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
			<div class="toolbar">
				<button
					type="button"
					:disabled="!hasHosts"
					:title="hasHosts ? undefined : t('diagram.noHost')"
					@click="generate"
				>
					<ActionIcon name="refresh" />{{ t('diagram.generate') }}
				</button>
				<button
					type="button"
					@click="showPreview"
				>
					<ActionIcon name="preview" />{{ t('diagram.preview') }}
				</button>
				<span class="spacer" />
				<button
					type="submit"
					:disabled="busy || !dirty"
				>
					<ActionIcon
						name="save"
						:busy="busy"
					/>{{ t('common.save') }}
				</button>
			</div>
			<p v-if="dirty">
				<small>{{ t('diagram.unsaved') }}</small>
			</p>
		</form>

		<section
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
		</section>
	</template>
</template>
