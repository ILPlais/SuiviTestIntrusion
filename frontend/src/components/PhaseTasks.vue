<!--
	Tâches d'une phase (deroulement-1, 11.08, maquette 05 de 15.01) : résumé
	(tâches, tâches achevées, temps passé), déclaration d'une tâche par l'équipe
	du test, et tableau par statut ; les tâches vérifiées et abandonnées
	partagent la dernière colonne, comme dans la maquette. Chaque carte mène à
	la fiche de la tâche, où se changent son statut, son résultat et ses liens.
	Les cartes ne se déplacent pas d'une colonne à l'autre : le changement de
	statut, avec son motif ou son résultat, se fait dans la fiche.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { createTask, fetchTasks, formatDuration, groupByStatus, phaseLabel, type Task, type TaskStatus, type TestPhase } from '../api/tasks'
import { fromLocalInput } from '../utils/dates'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Phase affichée. */
	phase: TestPhase
	/** Vrai si l'utilisateur déclare des tâches (équipe du test). */
	canManage: boolean
}>()

const emit = defineEmits<{
	/** Une tâche a été déclarée : les compteurs des onglets sont à relire. */
	changed: []
}>()

const { t } = useI18n()

/** Colonnes du tableau : la dernière réunit les tâches vérifiées et abandonnées. */
const COLUMNS: { key: string, statuses: TaskStatus[] }[] = [
	{ key: 'todo', statuses: ['todo'] },
	{ key: 'in_progress', statuses: ['in_progress'] },
	{ key: 'blocked', statuses: ['blocked'] },
	{ key: 'done', statuses: ['done'] },
	{ key: 'closed', statuses: ['verified', 'abandoned'] },
]

const tasks = ref<Task[]>([])
const loading = ref(true)
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)
const adding = ref(false)
const form = ref({ title: '', description: '', plannedStart: '', plannedEnd: '' })

const name = computed(() => phaseLabel(props.phase, t))
const groups = computed(() => groupByStatus(tasks.value))
const closed = computed(() => groups.value.done.length + groups.value.verified.length)
const timeSpent = computed(() => tasks.value.reduce((total, task) => total + (task.time_spent ?? 0), 0))

/**
 * Libellé d'une colonne, avec son nombre de tâches.
 *
 * @param column Colonne du tableau.
 * @param column.statuses Statuts réunis dans la colonne.
 * @returns Le libellé affiché.
 */
function columnLabel(column: { statuses: TaskStatus[] }): string {
	return column.statuses
		.map((status) => t('tasks.column', { status: t(`tasks.statuses.${status}`), count: groups.value[status].length }))
		.join(' · ')
}

/**
 * Charge les tâches de la phase.
 *
 * @param phaseId Identifiant de la phase.
 */
async function load(phaseId: string): Promise<void> {
	try {
		const received = await fetchTasks(props.testId, phaseId)
		// Réponse d'une phase quittée entre-temps : ignorée.
		if (phaseId === props.phase.id) {
			tasks.value = received
		}
	} catch {
		error.value = t('auth.unexpected')
	} finally {
		loading.value = false
	}
}

/** Déclare une tâche dans la phase, puis relit le tableau. */
async function submit(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		const created = await createTask(props.testId, {
			title: form.value.title.trim(),
			description: form.value.description.trim() || null,
			phase_id: props.phase.id,
			planned_start: fromLocalInput(form.value.plannedStart),
			planned_end: fromLocalInput(form.value.plannedEnd),
		})
		message.value = t('tasks.created', { reference: created.reference })
		form.value = { title: '', description: '', plannedStart: '', plannedEnd: '' }
		adding.value = false
		await load(props.phase.id)
		emit('changed')
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

watch(() => props.phase.id, (phaseId) => {
	loading.value = true
	error.value = null
	message.value = null
	adding.value = false
	void load(phaseId)
}, { immediate: true })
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
		<div class="toolbar">
			<p>{{ t('tasks.summary', { total: tasks.length, closed, time: formatDuration(timeSpent) }) }}</p>
			<span class="spacer" />
			<button
				v-if="canManage && phase.active"
				type="button"
				:aria-expanded="adding"
				@click="adding = !adding"
			>
				<ActionIcon name="create" />{{ t('tasks.newTask') }}
			</button>
		</div>

		<form
			v-if="adding"
			@submit.prevent="submit"
		>
			<fieldset class="panel">
				<legend>{{ t('tasks.newTaskLegend', { phase: name }) }}</legend>
				<label :for="`tache-titre-${phase.id}`">{{ t('tasks.title') }}</label>
				<input
					:id="`tache-titre-${phase.id}`"
					v-model="form.title"
					required
					maxlength="255"
				>
				<label :for="`tache-description-${phase.id}`">{{ t('tasks.description') }}</label>
				<textarea
					:id="`tache-description-${phase.id}`"
					v-model="form.description"
					rows="3"
					maxlength="10000"
					:aria-describedby="`tache-description-aide-${phase.id}`"
				/>
				<p :id="`tache-description-aide-${phase.id}`">
					{{ t('tasks.descriptionHint') }}
				</p>
				<div class="grid-2">
					<div>
						<label :for="`tache-debut-${phase.id}`">{{ t('tasks.plannedStart') }}</label>
						<input
							:id="`tache-debut-${phase.id}`"
							v-model="form.plannedStart"
							type="datetime-local"
						>
					</div>
					<div>
						<label :for="`tache-fin-${phase.id}`">{{ t('tasks.plannedEnd') }}</label>
						<input
							:id="`tache-fin-${phase.id}`"
							v-model="form.plannedEnd"
							type="datetime-local"
						>
					</div>
				</div>
				<div class="toolbar">
					<button
						type="submit"
						:disabled="busy"
					>
						<ActionIcon
							name="create"
							:busy="busy"
						/>{{ t('tasks.create') }}
					</button>
					<button
						type="button"
						@click="adding = false"
					>
						<ActionIcon name="cancel" />{{ t('common.cancel') }}
					</button>
				</div>
			</fieldset>
		</form>

		<div
			class="board"
			role="group"
			:aria-label="t('tasks.boardLabel', { phase: name })"
		>
			<section
				v-for="column in COLUMNS"
				:key="column.key"
				:aria-labelledby="`colonne-${phase.id}-${column.key}`"
			>
				<h3 :id="`colonne-${phase.id}-${column.key}`">
					{{ columnLabel(column) }}
				</h3>
				<ul v-if="column.statuses.some((status) => groups[status].length > 0)">
					<template
						v-for="status in column.statuses"
						:key="status"
					>
						<li
							v-for="task in groups[status]"
							:key="task.id"
							class="task-card"
						>
							<RouterLink :to="{ name: 'task', params: { id: testId, taskId: task.id } }">
								{{ task.reference }} {{ task.title }}
							</RouterLink>
							<span
								v-if="task.scope_objects.length > 0 || task.objectives.length > 0"
								class="task-meta"
							>
								{{ [...task.scope_objects.map((object) => object.label), ...task.objectives.map((objective) => objective.reference)].join(' · ') }}
							</span>
							<span
								v-if="task.status_reason"
								class="task-meta"
							>
								{{ t('tasks.reasonLine', { reason: task.status_reason }) }}
							</span>
							<span v-if="task.result">
								<span :class="['tag', task.result === 'vulnerable' ? 'tag-red' : task.result === 'not_vulnerable' ? 'tag-green' : 'tag-grey']">{{ t(`tasks.results.${task.result}`) }}</span>
								<template v-if="task.vulnerabilities.length > 0">
									{{ task.vulnerabilities.map((vulnerability) => vulnerability.reference).join(', ') }}
								</template>
							</span>
							<span
								v-if="status === 'abandoned' || status === 'verified'"
								class="tag tag-grey"
							>{{ t(`tasks.statuses.${status}`) }}</span>
							<span v-if="task.assignees.length > 0">{{ task.assignees.map((assignee) => assignee.name).join(', ') }}</span>
							<span
								v-else
								class="tag tag-outline"
							>{{ t('tasks.free') }}</span>
						</li>
					</template>
				</ul>
				<p v-else>
					{{ t('tasks.empty') }}
				</p>
			</section>
		</div>
	</template>
</template>
