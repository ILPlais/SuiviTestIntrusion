<!--
	Impact d'un départ sur les contenus chiffrés (ged-chiffree-9, 11.11) : tests
	ouverts (rechiffrement demandé), tests validés (révocation douce seule, limite
	affichée) et documents dont le compte est le seul détenteur, qui deviendront
	illisibles. Pour ces derniers, la case de confirmation explicite est exigée
	avant la suppression, l'incident ou la désaffectation.
-->
<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { DepartureImpact } from '../api/departures'
import LoadingThrobber from './LoadingThrobber.vue'

defineProps<{
	/** Impact lu sur le serveur, ou null pendant la lecture. */
	impact: DepartureImpact | null
	/** Vrai pour une désactivation pour incident : révocation forte partout. */
	incident?: boolean
}>()

/** Confirmation explicite du dernier détenteur. */
const confirmed = defineModel<boolean>({ default: false })

const { t } = useI18n()
</script>

<template>
	<div class="departure-impact">
		<p v-if="impact === null">
			<LoadingThrobber
				:label="t('departure.loading')"
				visible-label
			/>
		</p>
		<template v-else>
			<p v-if="incident">
				{{ t('departure.incidentTests') }}
			</p>
			<template v-else>
				<p v-if="impact.tests.open > 0">
					{{ t('departure.openTests', impact.tests.open) }}
				</p>
				<p
					v-if="impact.tests.validated > 0"
					role="note"
				>
					{{ t('departure.validatedTests', impact.tests.validated) }}
				</p>
			</template>
			<p v-if="impact.sole_holder_documents.length === 0">
				{{ t('departure.noContent') }}
			</p>
			<template v-else>
				<p role="alert">
					{{ t('departure.soleHolder') }}
				</p>
				<ul>
					<li
						v-for="document in impact.sole_holder_documents"
						:key="document.id"
					>
						{{ t('departure.soleHolderItem', { name: document.name, test: document.test ?? '' }) }}
					</li>
				</ul>
				<div class="checks">
					<label>
						<input
							v-model="confirmed"
							type="checkbox"
						>
						{{ t('departure.confirmLastHolder') }}
					</label>
				</div>
			</template>
		</template>
	</div>
</template>

<style scoped>
.departure-impact {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
}
</style>
