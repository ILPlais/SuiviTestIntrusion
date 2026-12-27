<!--
	Fiche d'une tâche (deroulement-1, 11.08, maquette 06 de 15.01) : statut et
	ses changements, détails (phase, assignés, dates, temps passé, résultat),
	description, liens vers les objectifs, les cibles du périmètre et les
	vulnérabilités, historique des statuts.

	La fiche se lit d'abord : le changement de statut, l'attribution et la
	modification s'ouvrent à la demande et se referment après l'enregistrement.
	Le statut se change aussi pendant une modification, dont la saisie reste.

	Le changement de statut ne propose que les statuts permis par l'API
	(`transitions`, selon les droits), sans en choisir un d'office : le résultat
	est demandé pour terminer, un motif pour bloquer ou abandonner, un commentaire
	pour rouvrir une tâche vérifiée. La fiche se modifie par l'équipe du test ;
	une tâche vérifiée est figée, sauf pour le chef de projet, qui seul supprime
	une tâche. Commentaires d'équipe et historique des champs viennent avec
	deroulement-4 et deroulement-5.

	Attribution (deroulement-2) : le chef de projet choisit les assignés, un
	membre de l'équipe prend une tâche libre. Verrou optimiste : quand un
	collègue a modifié la tâche depuis son ouverture, l'écriture est refusée, la
	fiche est relue et un avertissement le dit ; la saisie reste dans les
	formulaires, à enregistrer de nouveau (elle l'emporte) ou à abandonner.
-->
<script setup lang="ts">
import { computed, inject, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ApiError } from '../api/client'
import {
	assignTask,
	changeTaskStatus,
	claimTask,
	deleteTask,
	fetchLinkCandidates,
	fetchTask,
	formatDuration,
	phaseLabel,
	TASK_RESULTS,
	updateTask,
	type LinkCandidates,
	type TaskDetail,
	type TaskResult,
	type TaskStatus,
} from '../api/tasks'
import { scopeOptions } from '../api/scope'
import { TEST_CONTEXT } from '../api/testContext'
import ActionIcon from '../components/ActionIcon.vue'
import CheckMenu from '../components/CheckMenu.vue'
import ChangeHistory from '../components/ChangeHistory.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import TeamComments from '../components/TeamComments.vue'
import ToolExecutions from '../components/ToolExecutions.vue'
import { formatDateTime, fromLocalInput, toLocalInput } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
	/** Identifiant (ULID) de la tâche. */
	taskId: string
}>()

const { t, locale } = useI18n()
const router = useRouter()
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

const task = ref<TaskDetail | null>(null)
const loading = ref(true)
const missing = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/** Panneaux ouverts à la demande : changement de statut, attribution. */
const changingStatus = ref(false)
const assigning = ref(false)

/** Changement de statut en préparation. */
const statusForm = ref<{ to: TaskStatus | '', result: TaskResult | '', reason: string }>({ to: '', result: '', reason: '' })
/** Vrai si le statut que l'utilisateur avait choisi n'est plus permis : un autre est à choisir. */
const statusWithdrawn = ref(false)

/** Modification de la fiche : ouverte par « Modifier ». */
const editing = ref(false)
const candidates = ref<LinkCandidates | null>(null)
/** Vrai si le dernier chargement des entités à lier a échoué. */
const candidatesFailed = ref(false)
const form = ref({
	title: '',
	description: '',
	phaseId: '',
	plannedStart: '',
	plannedEnd: '',
	/** Minutes : v-model d'un champ « number » rend un nombre, ou '' quand le champ est vide. */
	timeSpent: '' as number | '',
	result: '' as TaskResult | '',
	objectiveIds: [] as string[],
	scopeObjectIds: [] as string[],
	vulnerabilityIds: [] as string[],
})

/** Comptes cochés par le chef de projet pour l'attribution. */
const assigneeIds = ref<number[]>([])
/** Avertissement du verrou optimiste : auteur (s'il est connu) et date de la modification concurrente. */
const conflict = ref<{ author: string | null, at: string } | null>(null)
/** Cadre de l'avertissement, qui reçoit le focus quand il apparaît. */
const conflictPanel = useTemplateRef<HTMLElement>('conflict-panel')
/** Message d'erreur, en tête de page. */
const errorLine = useTemplateRef<HTMLElement>('error-line')

/** Comptes proposés à l'attribution : membres disponibles et assignés actuels. */
const assigneeChoices = computed(() => {
	const current = task.value?.assignees ?? []
	const others = (task.value?.assignable ?? []).filter((member) => !current.some((assignee) => assignee.id === member.id))

	return [...current, ...others.map((member) => ({ ...member, available: true }))].sort((a, b) => a.name.localeCompare(b.name))
})

/** Phase de la tâche, parmi celles du test. */
const phase = computed(() => test.value?.phases.find((candidate) => candidate.id === task.value?.phase_id) ?? null)
/** Phases proposées à la modification : les phases actives, et la phase actuelle. */
const selectablePhases = computed(() => test.value?.phases.filter((candidate) => candidate.active || candidate.id === task.value?.phase_id) ?? [])
/** Choix des menus « Objectifs », « Cibles » et « Vulnérabilités ». */
const objectiveOptions = computed(() => (candidates.value?.objectives ?? []).map((objective) => ({ value: objective.id, label: `${objective.reference} ${objective.title}`, short: objective.reference })))
const targetOptions = computed(() => scopeOptions(candidates.value?.scopeObjects ?? [], t))
const vulnerabilityOptions = computed(() => (candidates.value?.vulnerabilities ?? []).map((vulnerability) => ({ value: vulnerability.id, label: `${vulnerability.reference} ${vulnerability.title}`, short: vulnerability.reference })))
/** Vrai si le changement préparé exige un motif ou un commentaire. */
const needsReason = computed(() => statusForm.value.to === 'blocked' || statusForm.value.to === 'abandoned' || (statusForm.value.to !== '' && task.value?.status === 'verified'))

/** Vrai si la tâche garde obligatoirement un résultat (11.08 : terminée ou vérifiée). */
const resultRequired = computed(() => task.value?.status === 'done' || task.value?.status === 'verified')

/**
 * Classe de badge d'un statut de tâche.
 *
 * @param status Statut de la tâche.
 * @returns Classe CSS du badge.
 */
function statusTag(status: TaskStatus): string {
	switch (status) {
		case 'in_progress':
			return 'tag-blue'
		case 'blocked':
			return 'tag-peach'
		case 'done':
		case 'verified':
			return 'tag-green'
		default:
			return 'tag-grey'
	}
}

/**
 * Date et heure lisibles, ou un tiret.
 *
 * @param iso Date ISO 8601, ou null.
 * @returns La date formatée.
 */
function when(iso: string | null): string {
	return iso === null ? '—' : formatDateTime(iso, locale.value) ?? iso
}

/**
 * Prépare la saisie d'un nouveau changement de statut. Aucun statut n'est
 * choisi d'avance : le premier permis est souvent « Bloquée ».
 *
 * @param received Fiche renvoyée par l'API.
 */
function fillStatus(received: TaskDetail): void {
	statusForm.value = { to: '', result: received.result ?? '', reason: '' }
	statusWithdrawn.value = false
}

/**
 * Accorde le changement de statut en préparation à la fiche relue, sans perdre
 * la saisie. Un statut visé qui n'est plus permis est retiré, jamais remplacé :
 * l'utilisateur choisit de nouveau, sinon il appliquerait un changement qu'il
 * n'a pas demandé. Le résultat suit la fiche tant qu'il n'a pas été modifié.
 *
 * @param received Fiche renvoyée par l'API.
 * @param previous Fiche affichée jusque-là.
 */
function adjustStatus(received: TaskDetail, previous: TaskDetail): void {
	const { to, result } = statusForm.value
	if (to !== '' && !received.transitions.includes(to)) {
		statusForm.value.to = ''
		statusWithdrawn.value = true
	}
	if (result === (previous.result ?? '')) {
		statusForm.value.result = received.result ?? ''
	}
}

/**
 * Remplit la saisie de la fiche.
 *
 * @param received Fiche renvoyée par l'API.
 */
function fillForm(received: TaskDetail): void {
	form.value = {
		title: received.title,
		description: received.description ?? '',
		phaseId: received.phase_id,
		plannedStart: toLocalInput(received.planned_start),
		plannedEnd: toLocalInput(received.planned_end),
		timeSpent: received.time_spent ?? '',
		result: received.result ?? '',
		objectiveIds: received.objectives.map((objective) => objective.id),
		scopeObjectIds: received.scope_objects.map((object) => object.id),
		vulnerabilityIds: received.vulnerabilities.map((vulnerability) => vulnerability.id),
	}
}

/**
 * Affiche une fiche relue ou renvoyée par une écriture. Une version qui a
 * avancé plus que par l'écriture de l'utilisateur trahit la modification d'un
 * collègue : elle est signalée. Le statut et les assignés en préparation sont
 * gardés, ces derniers parmi les comptes encore proposés.
 *
 * @param received Fiche renvoyée par l'API.
 * @param own Vrai si la fiche vient d'une écriture de l'utilisateur.
 */
function display(received: TaskDetail, own: boolean): void {
	const previous = task.value
	const pristine = previous === null || sameIds(assigneeIds.value, previous.assignees.map((assignee) => assignee.id))
	task.value = received
	if (pristine) {
		assigneeIds.value = received.assignees.map((assignee) => assignee.id)
	} else {
		const offered = new Set(assigneeChoices.value.map((choice) => choice.id))
		assigneeIds.value = assigneeIds.value.filter((id) => offered.has(id))
	}
	if (previous !== null) {
		adjustStatus(received, previous)
	}
	if (previous !== null && received.version - previous.version > (own ? 1 : 0)) {
		conflict.value = { author: own ? null : received.updated_by, at: received.updated_at }
	}
}

/**
 * Retire l'avertissement quand plus aucune saisie ne peut remplacer le travail
 * du collègue : ni fiche en cours de modification, ni assignés à enregistrer.
 */
function settleConflict(): void {
	const saved = task.value?.assignees.map((assignee) => assignee.id) ?? []
	if (!editing.value && sameIds(assigneeIds.value, saved)) {
		conflict.value = null
	}
}

/**
 * Compare deux listes d'identifiants, sans tenir compte de l'ordre.
 *
 * @param first Première liste.
 * @param second Seconde liste.
 * @returns Vrai si elles contiennent les mêmes identifiants.
 */
function sameIds(first: readonly number[], second: readonly number[]): boolean {
	return first.length === second.length && first.every((id) => second.includes(id))
}

/** Abandonne les saisies en cours : les formulaires se referment et reprennent la version enregistrée. */
function discardInput(): void {
	changingStatus.value = false
	assigning.value = false
	editing.value = false
	if (task.value !== null) {
		fillStatus(task.value)
		fillForm(task.value)
		assigneeIds.value = task.value.assignees.map((assignee) => assignee.id)
	}
	conflict.value = null
}

/**
 * Charge la tâche.
 *
 * @param taskId Identifiant de la tâche.
 */
async function load(taskId: string): Promise<void> {
	try {
		const received = await fetchTask(taskId)
		// Réponse d'une tâche quittée entre-temps : ignorée.
		if (taskId === props.taskId) {
			display(received, false)
			fillStatus(received)
			fillForm(received)
		}
	} catch (caught) {
		if (taskId === props.taskId) {
			missing.value = caught instanceof ApiError && caught.status === 404
			error.value = missing.value ? null : t('auth.unexpected')
		}
	} finally {
		if (taskId === props.taskId) {
			loading.value = false
		}
	}
}

/**
 * Exécute une écriture et annonce son résultat ; la fiche renvoyée remplace
 * l'affichée. Après un refus, la tâche est relue : un collègue a pu la
 * modifier. La réponse d'une tâche quittée entre-temps est ignorée.
 *
 * Un appel qui ne remplace aucune saisie (prise d'une tâche) donne son propre
 * message de conflit ; l'avertissement ne s'affiche alors que si une saisie est
 * en cours.
 *
 * @param change Appel à l'API, qui renvoie la fiche à jour.
 * @param done Message annoncé en cas de succès.
 * @param apply Reprise de la fiche reçue dans les formulaires.
 * @param refused Message d'un conflit (409) qui ne porte sur aucune saisie.
 * @returns Vrai si l'écriture a réussi et concerne toujours la tâche affichée.
 */
async function write(
	change: () => Promise<TaskDetail>,
	done: (received: TaskDetail) => string,
	apply: (received: TaskDetail) => void,
	refused?: string,
): Promise<boolean> {
	const taskId = props.taskId
	busy.value = true
	error.value = null
	message.value = null
	try {
		const received = await change()
		if (taskId !== props.taskId) {
			return false
		}
		display(received, true)
		apply(received)
		settleConflict()
		message.value = done(received)

		return true
	} catch (caught) {
		if (taskId === props.taskId) {
			const outdated = caught instanceof ApiError && caught.status === 409
			error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
			if (outdated && refused !== undefined) {
				error.value = refused
			}
			if (caught instanceof ApiError) {
				await reloadAfterRefusal(taskId, outdated && refused === undefined)
			}
			if (refused !== undefined && taskId === props.taskId) {
				settleConflict()
			}
		}

		return false
	} finally {
		if (taskId === props.taskId) {
			busy.value = false
		}
	}
}

/**
 * Relit la tâche après un refus : un collègue a pu en changer le statut ou la
 * fiche. Les saisies en cours restent affichées, comme le message du refus,
 * sauf pour un conflit de version, que l'avertissement explique mieux. Les
 * entités à lier sont relues avec la fiche : l'une d'elles a pu être supprimée.
 *
 * @param taskId Identifiant de la tâche.
 * @param outdated Vrai si l'API a refusé une version dépassée (409).
 */
async function reloadAfterRefusal(taskId: string, outdated: boolean): Promise<void> {
	try {
		const received = await fetchTask(taskId)
		if (taskId === props.taskId) {
			display(received, false)
			if (outdated && conflict.value !== null) {
				error.value = null
			}
			if (editing.value) {
				await loadCandidates()
			} else {
				fillForm(received)
			}
		}
	} catch (caught) {
		if (taskId === props.taskId && caught instanceof ApiError && caught.status === 404) {
			task.value = null
			error.value = null
			conflict.value = null
			missing.value = true
		}
	}
}

/**
 * Applique le changement de statut préparé. La fiche en cours de modification
 * garde sa saisie ; seul le résultat suit celui que fixe le nouveau statut. Le
 * test est relu : une tâche close n'est plus à réattribuer (menu du test).
 */
async function submitStatus(): Promise<void> {
	const current = task.value
	const to = statusForm.value.to
	if (current === null || to === '') {
		return
	}
	const done = await write(
		() => changeTaskStatus(
			current.id,
			to,
			needsReason.value ? statusForm.value.reason.trim() : null,
			to === 'done' && statusForm.value.result !== '' ? statusForm.value.result : null,
			current.version,
		),
		(received) => t('tasks.statusChanged', { status: t(`tasks.statuses.${received.status}`) }),
		(received) => {
			fillStatus(received)
			if (editing.value) {
				form.value.result = received.result ?? ''
			} else {
				fillForm(received)
			}
		},
	)
	if (done) {
		changingStatus.value = false
		await context?.refresh()
	}
}

/** Referme le changement de statut sans l'appliquer : la saisie est oubliée. */
function cancelStatus(): void {
	changingStatus.value = false
	error.value = null
	if (task.value !== null) {
		fillStatus(task.value)
	}
	settleConflict()
}

/** Referme l'attribution sans l'enregistrer : les assignés actuels sont recochés. */
function cancelAssignment(): void {
	assigning.value = false
	error.value = null
	assigneeIds.value = task.value?.assignees.map((assignee) => assignee.id) ?? []
	settleConflict()
}

/**
 * Reprend dans les formulaires une fiche dont seuls les assignés ont changé :
 * les saisies en cours restent.
 *
 * @param received Fiche renvoyée par l'API.
 */
function applyAssignment(received: TaskDetail): void {
	assigneeIds.value = received.assignees.map((assignee) => assignee.id)
	if (!editing.value) {
		fillForm(received)
	}
}

/** Enregistre les assignés choisis par le chef de projet. */
async function submitAssignees(): Promise<void> {
	const current = task.value
	if (current !== null && await write(() => assignTask(current.id, assigneeIds.value, current.version), () => t('tasks.assigned'), applyAssignment)) {
		assigning.value = false
		await context?.refresh()
	}
}

/** Prend la tâche libre. */
async function claim(): Promise<void> {
	const current = task.value
	if (current !== null) {
		await write(() => claimTask(current.id), (received) => t('tasks.claimed', { reference: received.reference }), applyAssignment, t('tasks.claimConflict', { reference: current.reference }))
	}
}

/**
 * Charge les entités à lier ; un échec laisse les liens actuels inchangés et
 * propose de réessayer. Une entité supprimée depuis l'ouverture de la fiche
 * sort de la saisie : sans case à décocher, elle ferait refuser chaque
 * enregistrement.
 */
async function loadCandidates(): Promise<void> {
	const testId = props.id
	candidatesFailed.value = false
	try {
		const received = await fetchLinkCandidates(testId)
		if (testId === props.id) {
			candidates.value = received
			form.value.objectiveIds = existing(form.value.objectiveIds, received.objectives)
			form.value.scopeObjectIds = existing(form.value.scopeObjectIds, received.scopeObjects)
			form.value.vulnerabilityIds = existing(form.value.vulnerabilityIds, received.vulnerabilities)
		}
	} catch {
		candidatesFailed.value = testId === props.id
	}
}

/**
 * Identifiants d'entités qui existent encore.
 *
 * @param ids Identifiants cochés.
 * @param entities Entités du test.
 * @returns Les identifiants présents parmi les entités.
 */
function existing(ids: readonly string[], entities: readonly { id: string }[]): string[] {
	return ids.filter((id) => entities.some((entity) => entity.id === id))
}

/** Ouvre la modification de la fiche et charge les entités à lier. */
async function startEditing(): Promise<void> {
	editing.value = true
	if (candidates.value === null) {
		await loadCandidates()
	}
}

/** Abandonne la modification : la saisie revient à la fiche enregistrée. */
function cancelEditing(): void {
	editing.value = false
	error.value = null
	if (task.value !== null) {
		fillForm(task.value)
	}
	settleConflict()
}

/** Enregistre la fiche modifiée. */
async function submitEdit(): Promise<void> {
	const current = task.value
	if (current === null) {
		return
	}
	const minutes = form.value.timeSpent
	const done = await write(() => updateTask(current.id, {
		title: form.value.title.trim(),
		description: form.value.description.trim() || null,
		phase_id: form.value.phaseId,
		planned_start: fromLocalInput(form.value.plannedStart),
		planned_end: fromLocalInput(form.value.plannedEnd),
		time_spent: minutes === '' ? null : minutes,
		...(current.status === 'abandoned' ? {} : { result: form.value.result === '' ? null : form.value.result }),
		objective_ids: form.value.objectiveIds,
		scope_object_ids: form.value.scopeObjectIds,
		vulnerability_ids: form.value.vulnerabilityIds,
	}, current.version), () => t('tasks.saved'), fillForm)
	if (done) {
		editing.value = false
		settleConflict()
		await context?.refresh()
	}
}

/** Supprime la tâche, après confirmation, et revient au déroulement. */
async function remove(): Promise<void> {
	const current = task.value
	if (current === null || !globalThis.confirm(t('tasks.confirmDelete', { reference: current.reference, title: current.title }))) {
		return
	}
	busy.value = true
	error.value = null
	try {
		await deleteTask(current.id)
		await router.push({ name: 'test-progress', params: { id: props.id } })
		// La tâche était peut-être à réattribuer (compteur du menu).
		await context?.refresh()
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

// L'avertissement est en tête de page, loin du bouton d'enregistrement : il
// prend le focus, sinon un second clic remplacerait le travail du collègue
// sans que l'utilisateur ait vu l'avertissement.
watch(conflict, async (current) => {
	if (current !== null) {
		await nextTick()
		conflictPanel.value?.focus()
	}
})

// Une erreur s'affiche aussi en tête de page : elle vient à l'écran quand le
// formulaire envoyé est plus bas.
watch(error, async (current) => {
	if (current !== null) {
		await nextTick()
		// Absent de jsdom (tests unitaires).
		errorLine.value?.scrollIntoView?.({ block: 'nearest' })
	}
})

watch(() => props.taskId, (taskId) => {
	task.value = null
	loading.value = true
	missing.value = false
	error.value = null
	message.value = null
	editing.value = false
	changingStatus.value = false
	assigning.value = false
	busy.value = false
	conflict.value = null
	assigneeIds.value = []
	candidates.value = null
	candidatesFailed.value = false
	void load(taskId)
}, { immediate: true })
</script>

<template>
	<p>
		<RouterLink :to="{ name: 'test-progress', params: { id } }">
			{{ t('tasks.back') }}
		</RouterLink>
	</p>
	<p v-if="missing">
		{{ t('tasks.notFound') }}
	</p>
	<p
		v-if="error"
		ref="error-line"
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
	<div
		v-if="conflict"
		ref="conflict-panel"
		class="warn"
		role="alert"
		tabindex="-1"
	>
		<p>
			{{ conflict.author ? t('tasks.conflict', { author: conflict.author, date: when(conflict.at) }) : t('tasks.conflictUnknown') }}
			{{ t('tasks.conflictHint') }}
			{{ task && task.transitions.length > 0 && statusWithdrawn && statusForm.to === '' ? t('tasks.conflictStatus') : '' }}
		</p>
		<button
			type="button"
			@click="discardInput"
		>
			<ActionIcon name="cancel" />{{ t('tasks.discardInput') }}
		</button>
	</div>
	<LoadingThrobber
		v-if="loading && !task"
		:label="t('common.loading')"
		visible-label
	/>
	<template v-if="task && test">
		<div class="test-banner">
			<h3>{{ task.reference }} — {{ task.title }}</h3>
			<span :class="['tag', statusTag(task.status)]">{{ t(`tasks.statuses.${task.status}`) }}</span>
			<span
				v-if="task.unattended"
				class="tag tag-yellow"
			>{{ t('tasks.unattended.tag') }}</span>
			<span class="spacer" />
			<!-- Une action principale à la fois : prendre une tâche libre passe avant son statut. -->
			<button
				v-if="task.transitions.length > 0 && !changingStatus"
				type="button"
				:class="{ quiet: task.can_claim }"
				@click="changingStatus = true"
			>
				<ActionIcon name="status" />{{ t('tasks.changeStatus') }}
			</button>
			<button
				v-if="task.can_claim"
				type="button"
				:disabled="busy"
				@click="claim"
			>
				<ActionIcon name="check" />{{ t('tasks.claim') }}
			</button>
			<button
				v-if="task.can_manage && !editing"
				type="button"
				class="quiet"
				@click="startEditing"
			>
				<ActionIcon name="edit" />{{ t('tasks.edit') }}
			</button>
			<button
				v-if="task.can_delete"
				type="button"
				class="danger"
				:disabled="busy"
				@click="remove"
			>
				<ActionIcon name="delete" />{{ t('tasks.delete') }}
			</button>
		</div>
		<p v-if="task.status === 'verified' && !task.can_manage">
			{{ t('tasks.verifiedLocked') }}
		</p>

		<div class="grid-wide-left">
			<div class="grid-column">
				<form
					v-if="changingStatus && task.transitions.length > 0"
					v-focus-first
					@submit.prevent="submitStatus"
				>
					<fieldset class="panel">
						<legend>{{ t('tasks.statusLegend') }}</legend>
						<label for="tache-statut">{{ t('tasks.targetStatus') }}</label>
						<select
							id="tache-statut"
							v-model="statusForm.to"
							required
						>
							<option
								v-if="statusForm.to === ''"
								value=""
								disabled
							>
								{{ t('tasks.chooseStatus') }}
							</option>
							<option
								v-for="status in task.transitions"
								:key="status"
								:value="status"
							>
								{{ t(`tasks.statuses.${status}`) }}
							</option>
						</select>
						<template v-if="statusForm.to === 'done'">
							<label for="tache-resultat-fin">{{ t('tasks.resultRequired') }}</label>
							<select
								id="tache-resultat-fin"
								v-model="statusForm.result"
								required
							>
								<option
									v-for="result in TASK_RESULTS"
									:key="result"
									:value="result"
								>
									{{ t(`tasks.resultHints.${result}`) }}
								</option>
							</select>
						</template>
						<template v-if="needsReason">
							<label for="tache-motif">{{ task.status === 'verified' ? t('tasks.reopenComment') : t('tasks.reason') }}</label>
							<textarea
								id="tache-motif"
								v-model="statusForm.reason"
								rows="2"
								required
								maxlength="1000"
							/>
						</template>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="status"
									:busy="busy"
								/>{{ t('tasks.applyStatus') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelStatus"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>

				<form
					v-if="editing"
					v-focus-first
					@submit.prevent="submitEdit"
				>
					<fieldset class="panel">
						<legend>{{ t('tasks.editLegend', { reference: task.reference }) }}</legend>
						<label for="tache-titre">{{ t('tasks.title') }}</label>
						<input
							id="tache-titre"
							v-model="form.title"
							required
							maxlength="255"
						>
						<label for="tache-description">{{ t('tasks.description') }}</label>
						<textarea
							id="tache-description"
							v-model="form.description"
							rows="4"
							maxlength="10000"
							aria-describedby="tache-description-aide"
						/>
						<p id="tache-description-aide">
							{{ t('tasks.descriptionHint') }}
						</p>
						<label for="tache-phase">{{ t('tasks.phase') }}</label>
						<select
							id="tache-phase"
							v-model="form.phaseId"
						>
							<option
								v-for="candidate in selectablePhases"
								:key="candidate.id"
								:value="candidate.id"
							>
								{{ candidate.position }}. {{ phaseLabel(candidate, t) }}
							</option>
						</select>
						<div class="grid-2">
							<div>
								<label for="tache-debut">{{ t('tasks.plannedStart') }}</label>
								<input
									id="tache-debut"
									v-model="form.plannedStart"
									type="datetime-local"
								>
							</div>
							<div>
								<label for="tache-fin">{{ t('tasks.plannedEnd') }}</label>
								<input
									id="tache-fin"
									v-model="form.plannedEnd"
									type="datetime-local"
								>
							</div>
						</div>
						<label for="tache-temps">{{ t('tasks.timeSpentMinutes') }}</label>
						<input
							id="tache-temps"
							v-model="form.timeSpent"
							type="number"
							min="0"
							max="1000000"
							step="1"
						>
						<template v-if="task.status !== 'abandoned'">
							<label for="tache-resultat">{{ t('tasks.result') }}</label>
							<select
								id="tache-resultat"
								v-model="form.result"
								:required="resultRequired"
							>
								<option
									v-if="!resultRequired"
									value=""
								>
									{{ t('tasks.noResult') }}
								</option>
								<option
									v-for="result in TASK_RESULTS"
									:key="result"
									:value="result"
								>
									{{ t(`tasks.resultHints.${result}`) }}
								</option>
							</select>
						</template>
						<div
							v-if="candidatesFailed"
							class="toolbar"
						>
							<p role="alert">
								{{ t('tasks.linksFailed') }}
							</p>
							<button
								type="button"
								@click="loadCandidates"
							>
								{{ t('tasks.linksRetry') }}
							</button>
						</div>
						<LoadingThrobber
							v-else-if="candidates === null"
							:label="t('tasks.linksLoading')"
							visible-label
						/>
						<template v-else>
							<CheckMenu
								id="tache-objectifs"
								v-model="form.objectiveIds"
								:label="t('tasks.objectives')"
								:options="objectiveOptions"
							/>
							<CheckMenu
								id="tache-cibles"
								v-model="form.scopeObjectIds"
								:label="t('tasks.targets')"
								:options="targetOptions"
							/>
							<CheckMenu
								id="tache-vulnerabilites"
								v-model="form.vulnerabilityIds"
								:label="t('tasks.vulnerabilities')"
								:options="vulnerabilityOptions"
							/>
						</template>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="save"
									:busy="busy"
								/>{{ t('common.save') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelEditing"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>

				<section
					v-if="!editing"
					class="panel"
					aria-labelledby="tache-description-titre"
				>
					<h4
						id="tache-description-titre"
						class="panel-title"
					>
						{{ t('tasks.descriptionHeading') }}
					</h4>
					<p class="task-description">
						{{ task.description ?? t('common.none') }}
					</p>
				</section>

				<!-- Colonne large : tableaux et sorties de commandes ne tiendraient pas à côté. -->
				<ToolExecutions
					v-if="test"
					:test-id="task.test_id"
					:phases="test.phases"
					:filter="{ task_id: task.id }"
					:can-create="test.can_upload_documents"
					:default-phase-id="task.phase_id"
					id-prefix="tache-executions"
				/>

				<TeamComments
					:subject="{ kind: 'task', id: task.id }"
					id-prefix="tache-commentaires"
				/>

				<ChangeHistory
					:test-id="task.test_id"
					type="task"
					:subject-id="task.id"
					:revision="task.version"
					id-prefix="tache-modifications"
				/>
			</div>

			<div class="grid-column">
				<section
					class="panel"
					aria-labelledby="tache-details"
				>
					<h4
						id="tache-details"
						class="panel-title"
					>
						{{ t('tasks.details') }}
					</h4>
					<dl>
						<dt>{{ t('tasks.phase') }}</dt>
						<dd>{{ phase ? `${phase.position}. ${phaseLabel(phase, t)}` : '—' }}</dd>
						<dt>{{ t('tasks.assignees') }}</dt>
						<dd>
							{{ task.assignees.length > 0 ? task.assignees.map((assignee) => assignee.available ? assignee.name : t('tasks.unavailable', { name: assignee.name })).join(', ') : t('tasks.free') }}
							<button
								v-if="task.can_assign && !assigning"
								type="button"
								class="link-button"
								@click="assigning = true"
							>
								{{ t('tasks.assignOpen') }}
							</button>
						</dd>
						<dt>{{ t('tasks.plannedStart') }}</dt>
						<dd>{{ when(task.planned_start) }}</dd>
						<dt>{{ t('tasks.plannedEnd') }}</dt>
						<dd>{{ when(task.planned_end) }}</dd>
						<dt>{{ t('tasks.actualStart') }}</dt>
						<dd>{{ when(task.actual_start) }}</dd>
						<dt>{{ t('tasks.actualEnd') }}</dt>
						<dd>{{ when(task.actual_end) }}</dd>
						<dt>{{ t('tasks.timeSpent') }}</dt>
						<dd>{{ task.time_spent === null ? '—' : formatDuration(task.time_spent) }}</dd>
						<dt>{{ t('tasks.result') }}</dt>
						<dd>{{ task.result ? t(`tasks.results.${task.result}`) : t('tasks.noResult') }}</dd>
						<template v-if="task.status_reason">
							<dt>{{ t('tasks.reason') }}</dt>
							<dd>{{ task.status_reason }}</dd>
						</template>
					</dl>
				</section>

				<form
					v-if="task.can_assign && assigning"
					v-focus-first
					@submit.prevent="submitAssignees"
				>
					<fieldset class="panel">
						<legend>{{ t('tasks.assignLegend') }}</legend>
						<div class="checks-column">
							<label
								v-for="choice in assigneeChoices"
								:key="choice.id"
							>
								<input
									v-model="assigneeIds"
									type="checkbox"
									:value="choice.id"
								> {{ choice.available ? choice.name : t('tasks.unavailable', { name: choice.name }) }}
							</label>
						</div>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="save"
									:busy="busy"
								/>{{ t('tasks.assign') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelAssignment"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>

				<section
					class="panel"
					aria-labelledby="tache-liens"
				>
					<h4
						id="tache-liens"
						class="panel-title"
					>
						{{ t('tasks.links') }}
					</h4>
					<dl>
						<dt>{{ t('tasks.objectives') }}</dt>
						<dd>{{ task.objectives.map((objective) => `${objective.reference} ${objective.title}`).join(', ') || t('tasks.noLink') }}</dd>
						<dt>{{ t('tasks.targets') }}</dt>
						<dd>{{ task.scope_objects.map((object) => object.label).join(', ') || t('tasks.noLink') }}</dd>
						<dt>{{ t('tasks.vulnerabilities') }}</dt>
						<dd>
							<template v-if="task.vulnerabilities.length > 0">
								<template
									v-for="(vulnerability, index) in task.vulnerabilities"
									:key="vulnerability.id"
								>
									{{ index > 0 ? ', ' : '' }}<RouterLink :to="{ name: 'vulnerability', params: { id, vulnerabilityId: vulnerability.id } }">
										{{ vulnerability.reference }}
									</RouterLink>
								</template>
							</template>
							<template v-else>
								{{ t('tasks.noLink') }}
							</template>
						</dd>
					</dl>
				</section>

				<section
					class="panel"
					aria-labelledby="tache-historique"
				>
					<h4
						id="tache-historique"
						class="panel-title"
					>
						{{ t('tasks.history') }}
					</h4>
					<ul>
						<li
							v-for="(change, index) in task.status_changes"
							:key="index"
						>
							<template v-if="change.from === null">
								{{ t('tasks.historyCreated', { date: when(change.changed_at), author: change.author ?? t('tasks.unknownAuthor'), to: t(`tasks.statuses.${change.to}`) }) }}
							</template>
							<template v-else>
								{{ t('tasks.historyLine', { date: when(change.changed_at), author: change.author ?? t('tasks.unknownAuthor'), from: t(`tasks.statuses.${change.from}`), to: t(`tasks.statuses.${change.to}`) }) }}
							</template>
							<template v-if="change.comment">
								{{ t('tasks.historyComment', { comment: change.comment }) }}
							</template>
						</li>
					</ul>
				</section>
			</div>
		</div>
	</template>
</template>
