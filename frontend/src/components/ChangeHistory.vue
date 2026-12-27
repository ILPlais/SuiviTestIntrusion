<!--
	Historique des modifications d'une entité (deroulement-5, 11.08) : date,
	auteur, champ, ancienne et nouvelle valeur. Réservé à l'équipe : pour le
	client final, l'API répond 403 et le tableau ne s'affiche pas.

	Les noms de champs et les valeurs connues (statuts, résultats, phases…)
	sont traduits ; les dates sont affichées dans le fuseau du navigateur ; le
	reste s'affiche tel quel, comme du texte.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { fetchHistory, type HistoryEntry, type HistorySubjectType } from '../api/history'
import { formatDateTime } from '../utils/dates'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Test de l'entité. */
	testId: string
	/** Type de l'entité. */
	type: HistorySubjectType
	/** Identifiant de l'entité (celui de la vulnérabilité pour une mesure). */
	subjectId: string
	/** Préfixe des identifiants HTML, unique dans la page. */
	idPrefix: string
	/** Niveau du titre, selon la page (4 par défaut). */
	level?: 3 | 4
	/** Change quand l'entité est enregistrée : l'historique est alors relu. */
	revision?: number | string
}>()

const { t, te, locale } = useI18n()

const entries = ref<HistoryEntry[]>([])
const loading = ref(true)
const hidden = ref(false)
const error = ref<string | null>(null)
/** L'historique se lit à l'occasion : il reste replié tant qu'on ne le demande pas. */
const open = ref(false)

/** Clé de rechargement : l'entité et sa révision. */
const key = computed(() => `${props.testId}/${props.type}/${props.subjectId}/${props.revision ?? ''}`)

/** Préfixes des traductions des valeurs connues, par type d'entité puis par champ. */
const VALUE_KEYS: Partial<Record<HistorySubjectType, Record<string, string>>> = {
	test: { status: 'tests.statuses', type: 'tests.types', exposure: 'tests.exposures' },
	task: { status: 'tasks.statuses', result: 'tasks.results' },
	vulnerability: { severity: 'vulnerabilities.severities' },
	remediation: { status: 'vulnerabilities.remediation.statuses', priority: 'vulnerabilities.remediation.priorities' },
}

/** Date ISO 8601 en UTC, telle que l'historique la conserve. */
const ISO_DATE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/

/**
 * Libellé d'un champ : traduit s'il est connu, sinon son nom technique.
 *
 * @param field Nom du champ.
 * @returns Le libellé affiché.
 */
function fieldLabel(field: string): string {
	return te(`history.fields.${field}`) ? t(`history.fields.${field}`) : field
}

/**
 * Valeur affichée d'un champ : vide, date locale, valeur traduite ou texte brut.
 *
 * @param field Nom du champ.
 * @param value Valeur conservée.
 * @returns La valeur affichée.
 */
function valueLabel(field: string, value: string | null): string {
	if (value === null || value === '') {
		return t('history.empty')
	}
	if (ISO_DATE.test(value)) {
		return formatDateTime(value, locale.value) ?? value
	}
	const prefix = field === 'phase_id' ? 'tests.phaseNames' : VALUE_KEYS[props.type]?.[field]
	if (prefix !== undefined && te(`${prefix}.${value}`)) {
		return t(`${prefix}.${value}`)
	}
	if (value === 'true' || value === 'false') {
		return t(`history.${value}`)
	}

	return value
}

/**
 * Charge l'historique de l'entité courante.
 */
async function load(): Promise<void> {
	const requested = key.value
	loading.value = true
	error.value = null
	try {
		const received = await fetchHistory(props.testId, props.type, props.subjectId)
		if (requested === key.value) {
			entries.value = received
			hidden.value = false
		}
	} catch (caught) {
		if (requested !== key.value) {
			return
		}
		if (caught instanceof ApiError && caught.status === 403) {
			hidden.value = true
		} else {
			error.value = t('auth.unexpected')
		}
	} finally {
		if (requested === key.value) {
			loading.value = false
		}
	}
}

watch(key, () => {
	void load()
}, { immediate: true })
</script>

<template>
	<section
		v-if="!hidden"
		class="panel soft"
		:aria-labelledby="`${idPrefix}-titre`"
	>
		<component
			:is="`h${level ?? 4}`"
			:id="`${idPrefix}-titre`"
			class="panel-title"
		>
			{{ t('history.title') }}
		</component>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<p
			v-else-if="error"
			role="alert"
		>
			{{ error }}
		</p>
		<p v-else-if="entries.length === 0">
			{{ t('history.none') }}
		</p>
		<button
			v-if="!loading && entries.length > 0"
			type="button"
			class="link-button"
			:aria-expanded="open"
			:aria-controls="open ? `${idPrefix}-table` : undefined"
			@click="open = !open"
		>
			{{ open ? t('history.collapse') : t('history.expand', entries.length) }}
		</button>
		<table
			v-if="!loading && open && entries.length > 0"
			:id="`${idPrefix}-table`"
		>
			<caption class="visually-hidden">
				{{ t('history.caption') }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('history.date') }}
					</th>
					<th scope="col">
						{{ t('history.author') }}
					</th>
					<th scope="col">
						{{ t('history.field') }}
					</th>
					<th scope="col">
						{{ t('history.before') }}
					</th>
					<th scope="col">
						{{ t('history.after') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="entry in entries"
					:key="entry.id"
				>
					<td>{{ formatDateTime(entry.changed_at, locale) }}</td>
					<td>{{ entry.author ?? t('history.unknownAuthor') }}</td>
					<td>{{ fieldLabel(entry.field) }}</td>
					<td class="history-value">
						{{ valueLabel(entry.field, entry.old_value) }}
					</td>
					<td class="history-value">
						{{ valueLabel(entry.field, entry.new_value) }}
					</td>
				</tr>
			</tbody>
		</table>
	</section>
</template>

<style scoped>
.history-value {
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
</style>
