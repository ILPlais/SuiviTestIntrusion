<!--
	Déroulement d'un test (maquette 05 de 15.01, 11.08) : onglet des objectifs
	(engagement-6) ; les onglets des phases et leurs tâches viennent avec
	deroulement-1 et deroulement-2.

	Le test vient du gabarit TestLayout (TEST_CONTEXT) : les objectifs se
	modifient par l'équipe du test, comme le périmètre.
-->
<script setup lang="ts">
import { computed, inject, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { TEST_CONTEXT } from '../api/testContext'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import TestObjectives from '../components/TestObjectives.vue'

defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t } = useI18n()
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

/** Onglets de l'écran ; les phases s'y ajouteront (deroulement-1). */
const TABS = ['objectives'] as const

const tab = ref<typeof TABS[number]>('objectives')
const objectiveCount = ref<number | null>(null)

/**
 * Libellé d'un onglet, avec son compteur une fois connu.
 *
 * @param name Onglet.
 * @returns Le libellé affiché.
 */
function tabLabel(name: typeof TABS[number]): string {
	return objectiveCount.value === null
		? t(`progress.tabs.${name}`)
		: t('progress.tabWithCount', { label: t(`progress.tabs.${name}`), count: objectiveCount.value })
}
</script>

<template>
	<LoadingThrobber
		v-if="!test"
		:label="t('common.loading')"
	/>
	<template v-else>
		<div
			class="tabs"
			role="tablist"
			:aria-label="t('progress.tabsLabel')"
		>
			<button
				v-for="name in TABS"
				:id="`deroulement-onglet-${name}`"
				:key="name"
				type="button"
				role="tab"
				:aria-selected="tab === name"
				:aria-controls="`deroulement-panneau-${name}`"
				@click="tab = name"
			>
				{{ tabLabel(name) }}
			</button>
		</div>
		<div
			v-show="tab === 'objectives'"
			id="deroulement-panneau-objectives"
			role="tabpanel"
			aria-labelledby="deroulement-onglet-objectives"
		>
			<TestObjectives
				:test-id="id"
				:can-manage="test.can_manage_scope"
				@count="objectiveCount = $event"
			/>
		</div>
	</template>
</template>
