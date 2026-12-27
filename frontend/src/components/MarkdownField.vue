<!--
	Champ de texte riche (engagement-1) : saisie en Markdown, avec un aperçu rendu
	par le module de rendu. Le texte reste du Markdown jusque dans l'API.
-->
<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import MarkdownView from '../render/MarkdownView.vue'

defineProps<{
	/** Libellé du champ. */
	label: string
	/** Nombre maximal de caractères. */
	maxlength?: number
}>()

/** Texte Markdown saisi. */
const model = defineModel<string>({ default: '' })

const { t } = useI18n()
const id = useId()
const preview = ref(false)
</script>

<template>
	<div class="markdown-field">
		<div class="toolbar">
			<label :for="id"><strong>{{ label }}</strong></label>
			<button
				type="button"
				class="link-button"
				:aria-pressed="preview"
				@click="preview = !preview"
			>
				{{ preview ? t('markdown.edit') : t('markdown.preview') }}
			</button>
		</div>
		<small :id="`${id}-aide`">{{ t('markdown.help') }}</small>
		<textarea
			v-if="!preview"
			:id="id"
			v-model="model"
			rows="8"
			:maxlength="maxlength ?? 20000"
			:aria-describedby="`${id}-aide`"
		/>
		<MarkdownView
			v-else
			:source="model"
		/>
	</div>
</template>

<style scoped>
.markdown-field {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 0.3lh;
	max-width: 100%;
}
</style>
