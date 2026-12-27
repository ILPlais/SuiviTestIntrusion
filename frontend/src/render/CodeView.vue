<!--
	Affiche une commande ou une sortie d'outil colorée par PrismJS (deroulement-6,
	11.08) : HTML produit et assaini par le module de rendu (13.04), inséré sans
	v-html, par la politique Trusted Types `sti-render`.
-->
<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { highlightToTrustedHtml } from './highlight'

const props = defineProps<{
	/** Texte déchiffré. */
	code: string
	/** Langage PrismJS, ou null pour du texte brut. */
	language: string | null
	/** Nom accessible du bloc (commande, sortie). */
	label: string
}>()

const container = ref<HTMLElement | null>(null)

/** Réécrit le bloc à partir du texte et du langage courants. */
function render(): void {
	if (container.value) {
		// TrustedHTML ou chaîne assainie : le type DOM n'accepte que string.
		container.value.innerHTML = highlightToTrustedHtml(props.code, props.language) as string
	}
}

onMounted(render)
watch(() => [props.code, props.language], render)
</script>

<template>
	<!-- Pas de classe language-* : rien que Prism pourrait colorer de lui-même. -->
	<pre
		class="code-view"
		tabindex="0"
		:aria-label="label"
	><code ref="container" /></pre>
</template>

<style scoped>
.code-view {
	max-height: 40lh;
	overflow: auto;
	padding: 0.5lh 1.5ch;
	border-inline-start: 4px solid var(--surface1);
	white-space: pre;
}

/* Thème sombre seulement : en clair, ce fond ferait perdre au rouge des balises le contraste requis (4,5:1). */
[data-webtui-theme='catppuccin-mocha'] .code-view {
	background: var(--mantle);
}

/* Jetons PrismJS : couleurs du thème Catppuccin (variables de WebTUI). */
.code-view :deep(.token.comment),
.code-view :deep(.token.prolog) {
	color: var(--overlay1, gray);
}

.code-view :deep(.token.keyword),
.code-view :deep(.token.selector) {
	color: var(--mauve, purple);
}

.code-view :deep(.token.string),
.code-view :deep(.token.attr-value) {
	color: var(--green, green);
}

.code-view :deep(.token.number),
.code-view :deep(.token.boolean),
.code-view :deep(.token.constant) {
	color: var(--peach, orange);
}

.code-view :deep(.token.function),
.code-view :deep(.token.class-name) {
	color: var(--blue, blue);
}

.code-view :deep(.token.variable),
.code-view :deep(.token.property),
.code-view :deep(.token.tag) {
	color: var(--red, red);
}

.code-view :deep(.token.operator),
.code-view :deep(.token.punctuation) {
	color: var(--subtext1, inherit);
}

.code-view :deep(.token.inserted) {
	color: var(--green, green);
}

.code-view :deep(.token.deleted) {
	color: var(--red, red);
}
</style>
