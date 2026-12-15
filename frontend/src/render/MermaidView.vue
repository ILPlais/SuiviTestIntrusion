<!--
	Affiche un diagramme Mermaid (engagement-6) : SVG produit en mode strict,
	assaini par DOMPurify et inséré par la politique Trusted Types `sti-render`
	(13.04), sans v-html. Une source invalide est signalée par l'événement
	`error`, avec le message de Mermaid, que l'appelant affiche comme du texte.
-->
<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import { renderMermaid } from './mermaid'

const props = defineProps<{
	/** Source Mermaid à afficher. */
	source: string
	/** Nom accessible du diagramme (par exemple « Diagramme du réseau »). */
	label: string
}>()

const emit = defineEmits<{
	/** Rendu terminé : message d'erreur de Mermaid, ou null si le diagramme s'affiche. */
	rendered: [error: string | null]
}>()

const { t } = useI18n()
const container = ref<HTMLElement | null>(null)
const busy = ref(false)

/** Numéro du dernier rendu demandé : un rendu dépassé n'écrit rien. */
let latest = 0

/** Rend la source courante dans le conteneur. */
async function render(): Promise<void> {
	const request = ++latest
	busy.value = true
	const result = await renderMermaid(props.source)
	if (request !== latest || !container.value) {
		return
	}

	busy.value = false
	// TrustedHTML ou chaîne assainie : le type DOM n'accepte que string.
	container.value.innerHTML = (result.svg ?? '') as string
	emit('rendered', result.error)
}

onMounted(render)
watch(() => props.source, render)
</script>

<template>
	<LoadingThrobber
		v-if="busy"
		:label="t('diagram.rendering')"
	/>
	<figure
		class="diagram"
		:aria-label="label"
	>
		<div ref="container" />
	</figure>
</template>
