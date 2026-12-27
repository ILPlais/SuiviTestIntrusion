<!--
	Tâches d'une phase (deroulement-1, 11.08, maquette 05 de 15.01) : résumé
	(tâches, tâches achevées, temps passé), déclaration d'une tâche par l'équipe
	du test (formulaire ouvert à la demande), et tableau par statut ; les tâches
	vérifiées et abandonnées partagent la dernière colonne, comme dans la
	maquette. Chaque carte mène à la fiche de la tâche, où se changent son
	statut, son résultat et ses liens ; une tâche bloquée a une bordure pêche.
	Une tâche libre se prend depuis sa carte (« M'attribuer »), et le tableau se
	filtre par assigné ou sur les tâches libres (deroulement-2).
	Les cartes ne se déplacent pas d'une colonne à l'autre : le changement de
	statut, avec son motif ou son résultat, se fait dans la fiche.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	claimTask,
	createTask,
	fetchTasks,
	filterByAssignee,
	formatDuration,
	groupByStatus,
	phaseLabel,
	type Task,
	type TaskStatus,
	type TestPhase,
} from '../api/tasks'
import { fromLocalInput } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'
import NfIcon from './NfIcon.vue'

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
/** Vrai pendant la déclaration d'une tâche, ouverte à la demande. */
const adding = ref(false)
const form = ref({ title: '', description: '', plannedStart: '', plannedEnd: '' })

/** Filtre du tableau : un compte, les tâches libres, ou null pour toutes. */
const assigneeFilter = ref<number | 'free' | null>(null)

const name = computed(() => phaseLabel(props.phase, t))
const groups = computed(() => groupByStatus(filterByAssignee(tasks.value, assigneeFilter.value)))
const closed = computed(() => tasks.value.filter((task) => task.status === 'done' || task.status === 'verified').length)
/** Assignés des tâches de la phase, dans l'ordre de leur nom. */
const assignees = computed(() => [...new Map(tasks.value.flatMap((task) => task.assignees).map((assignee) => [assignee.id, assignee])).values()]
	.sort((a, b) => a.name.localeCompare(b.name)))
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

/**
 * Prend une tâche libre, puis relit le tableau : en cas de refus, un collègue
 * l'a sans doute prise entre-temps.
 *
 * @param task Tâche à prendre.
 */
async function claim(task: Task): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		await claimTask(task.id)
		message.value = t('tasks.claimed', { reference: task.reference })
	} catch (caught) {
		if (caught instanceof ApiError) {
			error.value = caught.status === 409 ? t('tasks.claimConflict', { reference: task.reference }) : caught.firstMessage()
		} else {
			error.value = t('auth.unexpected')
		}
	}
	await load(props.phase.id)
	busy.value = false
}

/** Referme la déclaration d'une tâche et oublie la saisie. */
function close(): void {
	adding.value = false
	form.value = { title: '', description: '', plannedStart: '', plannedEnd: '' }
}

/** Abandonne la saisie, avec l'erreur qu'elle a pu provoquer. */
function cancel(): void {
	close()
	error.value = null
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
		close()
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
	message.value = null
	cancel()
	assigneeFilter.value = null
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
			<label v-if="tasks.length > 0">
				{{ t('tasks.assigneeFilter') }}
				<select v-model="assigneeFilter">
					<option :value="null">
						{{ t('tasks.allAssignees') }}
					</option>
					<option value="free">
						{{ t('tasks.freeOnly') }}
					</option>
					<option
						v-for="assignee in assignees"
						:key="assignee.id"
						:value="assignee.id"
					>
						{{ assignee.name }}
					</option>
				</select>
			</label>
			<button
				v-if="canManage && phase.active"
				type="button"
				:class="{ quiet: adding }"
				:aria-expanded="adding"
				@click="adding ? cancel() : (adding = true)"
			>
				<ActionIcon name="create" />{{ t('tasks.newTask') }}
			</button>
		</div>

		<form
			v-if="adding"
			v-focus-first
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
				<small :id="`tache-description-aide-${phase.id}`">{{ t('tasks.descriptionHint') }}</small>
				<div class="planned">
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
				<div class="form-actions">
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
						class="quiet"
						@click="cancel"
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
							:class="{ 'task-blocked': status === 'blocked' }"
						>
							<RouterLink :to="{ name: 'task', params: { id: testId, taskId: task.id } }">
								{{ task.reference }} {{ task.title }}
							</RouterLink>
							<small v-if="task.scope_objects.length > 0 || task.objectives.length > 0">
								{{ [...task.scope_objects.map((object) => object.label), ...task.objectives.map((objective) => objective.reference)].join(' · ') }}
							</small>
							<small v-if="task.status_reason">
								{{ t('tasks.reasonLine', { reason: task.status_reason }) }}
							</small>
							<span
								v-if="task.result"
								class="card-line"
							>
								<span :class="['tag', task.result === 'vulnerable' ? 'tag-red' : task.result === 'not_vulnerable' ? 'tag-green' : 'tag-grey']">{{ t(`tasks.results.${task.result}`) }}</span>
								<template v-if="task.vulnerabilities.length > 0">
									{{ task.vulnerabilities.map((vulnerability) => vulnerability.reference).join(', ') }}
								</template>
							</span>
							<span
								v-if="status === 'abandoned' || status === 'verified'"
								class="tag tag-grey"
							>{{ t(`tasks.statuses.${status}`) }}</span>
							<span v-if="task.assignees.length > 0">
								<NfIcon name="profile" />
								{{ task.assignees.map((assignee) => assignee.name).join(', ') }}
								<span
									v-if="task.unattended"
									class="tag tag-yellow"
								>{{ t('tasks.unattended.tag') }}</span>
							</span>
							<span
								v-else
								class="card-line"
							>
								<span class="tag tag-outline">{{ t('tasks.free') }}</span>
								<button
									v-if="task.can_claim"
									type="button"
									:disabled="busy"
									:aria-label="t('tasks.claimNamed', { reference: task.reference })"
									@click="claim(task)"
								>
									{{ t('tasks.claim') }}
								</button>
							</span>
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

<style scoped>
/* Dates prévues : côte à côte, l'une sous l'autre quand la place manque. */
.planned {
	display: flex;
	flex-wrap: wrap;
	gap: 0.5lh 2ch;
}

.planned > div {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
}

.planned input {
	width: 30ch;
}

/* Carte plus sombre que la page (maquette 05) : son bouton s'en détache. */
.task-card {
	background: var(--mantle);
}

.task-blocked {
	border-color: var(--peach);
}

/* Résultat et vulnérabilités, ou « Libre » et « M'attribuer » : sur une ligne, espacés. */
.card-line {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 0.2lh 1ch;
}
</style>
