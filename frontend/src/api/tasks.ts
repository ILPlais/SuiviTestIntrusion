/**
 * Phases et tâches d'un test (deroulement-1, 11.08) : phases par défaut
 * désactivables et phases ajoutées par le chef de projet ; tâches numérotées
 * T-001, leurs six statuts, leur résultat et leurs liens vers les objectifs,
 * les objets du périmètre et les vulnérabilités du test.
 *
 * Les statuts qu'une tâche peut prendre viennent du serveur (`transitions`),
 * selon les droits de l'utilisateur : l'interface ne propose que ceux-là.
 *
 * Attribution et verrou optimiste (deroulement-2) : chaque écriture envoie la
 * `version` chargée ; l'API la refuse (409) si la tâche a changé depuis.
 */
import { deleteJson, getJson, patchJson, postJson, putJson } from './client'
import type { Objective } from './objectives'
import type { ScopeObject, ScopeObjectType } from './scope'
import type { Vulnerability } from './vulnerabilities'

/** Code d'une phase : une des cinq phases par défaut, ou une phase ajoutée. */
export type PhaseCode = 'reconnaissance' | 'enumeration' | 'exploitation' | 'post_exploitation' | 'cleanup' | 'custom'

/** Phase d'un test, avec ses compteurs de tâches (GET /tests/{id}/phases). */
export interface TestPhase {
	id: string
	code: PhaseCode
	/** Nom d'une phase ajoutée ; null pour une phase par défaut, nommée par son code. */
	name: string | null
	position: number
	active: boolean
	task_count: number
	/** Tâches terminées ou vérifiées. */
	closed_task_count: number
	/** Vrai si l'utilisateur est chef de projet (ajout, renommage, activation). */
	can_manage: boolean
}

/** Statuts d'une tâche, dans l'ordre des colonnes du tableau (11.08). */
export const TASK_STATUSES = ['todo', 'in_progress', 'blocked', 'done', 'verified', 'abandoned'] as const

/** Statut d'une tâche. */
export type TaskStatus = typeof TASK_STATUSES[number]

/** Résultats d'une tâche (11.08, Résultat). */
export const TASK_RESULTS = ['vulnerable', 'not_vulnerable', 'not_applicable', 'inconclusive'] as const

/** Résultat d'une tâche. */
export type TaskResult = typeof TASK_RESULTS[number]

/** Assigné d'une tâche. */
export interface TaskAssignee {
	id: number
	name: string
	/** Faux si le compte est désactivé ou n'est plus dans l'équipe du test ; toujours vrai pour qui n'est pas chef de projet. */
	available: boolean
}

/** Tâche d'un test. */
export interface Task {
	id: string
	test_id: string
	phase_id: string
	number: number
	/** T-001, T-002… attribuée par le serveur, jamais réattribuée. */
	reference: string
	title: string
	description: string | null
	status: TaskStatus
	/** Motif d'un blocage ou d'un abandon. */
	status_reason: string | null
	result: TaskResult | null
	planned_start: string | null
	planned_end: string | null
	actual_start: string | null
	actual_end: string | null
	/** Effort de l'équipe, en minutes. */
	time_spent: number | null
	/** Aucun assigné : tâche libre. */
	assignees: TaskAssignee[]
	/** Vrai pour une tâche ouverte dont plus aucun assigné n'est disponible (à réattribuer) ; signalé au seul chef de projet. */
	unattended: boolean
	objectives: { id: string, reference: string, title: string }[]
	scope_objects: { id: string, type: ScopeObjectType, label: string }[]
	vulnerabilities: { id: string, reference: string, title: string }[]
	created_at: string
	updated_at: string
	/** Auteur de la dernière écriture, ou null (compte supprimé). */
	updated_by: string | null
	/** Augmente à chaque écriture : renvoyée pour détecter une modification concurrente. */
	version: number
	/** Vrai si l'utilisateur peut modifier la fiche (une tâche vérifiée est figée, sauf pour le chef de projet). */
	can_manage: boolean
	/** Vrai si l'utilisateur peut supprimer la tâche (chef de projet). */
	can_delete: boolean
	/** Vrai si l'utilisateur peut attribuer la tâche (chef de projet). */
	can_assign: boolean
	/** Vrai si l'utilisateur peut prendre la tâche : libre, ouverte, et il est de l'équipe. */
	can_claim: boolean
	/** Statuts que l'utilisateur peut donner à la tâche. */
	transitions: TaskStatus[]
}

/** Entrée de l'historique des statuts d'une tâche ; `from` est null pour la création. */
export interface TaskStatusChange {
	from: TaskStatus | null
	to: TaskStatus
	author: string | null
	comment: string | null
	changed_at: string
}

/** Fiche complète d'une tâche (GET /tasks/{id}). */
export interface TaskDetail extends Task {
	/** Membres disponibles de l'équipe, à qui le chef de projet attribue la tâche ; vide pour les autres. */
	assignable: { id: number, name: string }[]
	/** Du plus récent au plus ancien. */
	status_changes: TaskStatusChange[]
}

/** Champs envoyés pour déclarer ou modifier une tâche ; un champ absent est inchangé. */
export interface TaskFields {
	title?: string
	description?: string | null
	phase_id?: string
	planned_start?: string | null
	planned_end?: string | null
	time_spent?: number | null
	result?: TaskResult | null
	objective_ids?: string[]
	scope_object_ids?: string[]
	vulnerability_ids?: string[]
}

/** Entités du test auxquelles une tâche peut se lier. */
export interface LinkCandidates {
	objectives: Objective[]
	scopeObjects: ScopeObject[]
	vulnerabilities: Vulnerability[]
}

/**
 * Nom affiché d'une phase : son nom propre pour une phase ajoutée, le nom
 * traduit de son code pour une phase par défaut.
 *
 * @param phase Phase (code et nom).
 * @param phase.code Code de la phase.
 * @param phase.name Nom d'une phase ajoutée, ou null.
 * @param translate Fonction de traduction de vue-i18n.
 * @returns Le nom de la phase.
 */
export function phaseLabel(phase: { code: string, name?: string | null }, translate: (key: string) => string): string {
	return phase.name ?? translate(`tests.phaseNames.${phase.code}`)
}

/**
 * Range des tâches par statut, dans l'ordre des colonnes ; chaque colonne garde
 * l'ordre des numéros.
 *
 * @param tasks Tâches d'une phase.
 * @returns Les tâches de chaque statut.
 */
export function groupByStatus(tasks: readonly Task[]): Record<TaskStatus, Task[]> {
	const groups = Object.fromEntries(TASK_STATUSES.map((status) => [status, [] as Task[]])) as Record<TaskStatus, Task[]>
	for (const task of [...tasks].sort((a, b) => a.number - b.number)) {
		groups[task.status].push(task)
	}

	return groups
}

/**
 * Durée en minutes écrite « 3 h 40 » (11.08 : temps passé).
 *
 * @param minutes Durée en minutes.
 * @returns La durée en heures et minutes.
 */
export function formatDuration(minutes: number): string {
	return `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`
}

/**
 * Lit toutes les pages d'une liste paginée de l'API.
 *
 * @param path Chemin, avec ses paramètres de tri.
 * @returns Les éléments de toutes les pages.
 */
async function fetchAll<T>(path: string): Promise<T[]> {
	const all: T[] = []
	for (let page = 1, last = 1; page <= last; page++) {
		const response = await getJson<{ data: T[], meta: { last_page: number } }>(`${path}&page=${page}`)
		all.push(...response.data)
		last = response.meta.last_page
	}

	return all
}

/**
 * Phases d'un test, actives ou non, dans l'ordre.
 *
 * @param testId Identifiant du test.
 * @returns Les phases et leurs compteurs.
 */
export async function fetchPhases(testId: string): Promise<TestPhase[]> {
	return (await getJson<{ data: TestPhase[] }>(`/tests/${encodeURIComponent(testId)}/phases`)).data
}

/**
 * Ajoute une phase au test, après les autres (chef de projet).
 *
 * @param testId Identifiant du test.
 * @param name Nom de la phase.
 * @returns La phase créée.
 */
export async function createPhase(testId: string, name: string): Promise<TestPhase> {
	return (await postJson<{ data: TestPhase }>(`/tests/${encodeURIComponent(testId)}/phases`, { name })).data
}

/**
 * Renomme une phase ajoutée, ou l'active ou la désactive (chef de projet).
 *
 * @param id Identifiant de la phase.
 * @param fields Nom ou activation.
 * @param fields.name Nouveau nom (phase ajoutée seulement).
 * @param fields.active Activation.
 * @returns La phase à jour.
 */
export async function updatePhase(id: string, fields: { name?: string, active?: boolean }): Promise<TestPhase> {
	return (await patchJson<{ data: TestPhase }>(`/phases/${encodeURIComponent(id)}`, fields)).data
}

/**
 * Tâches d'un test, éventuellement d'une seule phase.
 *
 * @param testId Identifiant du test.
 * @param phaseId Identifiant de la phase, ou undefined pour toutes.
 * @returns Les tâches, dans l'ordre de leur numéro.
 */
export async function fetchTasks(testId: string, phaseId?: string): Promise<Task[]> {
	const filter = phaseId === undefined ? '' : `&filter[phase_id]=${encodeURIComponent(phaseId)}`

	return fetchAll<Task>(`/tests/${encodeURIComponent(testId)}/tasks?sort=number&order=asc&limit=200${filter}`)
}

/**
 * Fiche d'une tâche, avec l'historique de ses statuts.
 *
 * @param id Identifiant de la tâche.
 * @returns La tâche.
 */
export async function fetchTask(id: string): Promise<TaskDetail> {
	return (await getJson<{ data: TaskDetail }>(`/tasks/${encodeURIComponent(id)}`)).data
}

/**
 * Déclare une tâche « À faire ».
 *
 * @param testId Identifiant du test.
 * @param fields Champs de la fiche (titre et phase obligatoires).
 * @returns La tâche créée.
 */
export async function createTask(testId: string, fields: TaskFields): Promise<TaskDetail> {
	return (await postJson<{ data: TaskDetail }>(`/tests/${encodeURIComponent(testId)}/tasks`, fields)).data
}

/**
 * Modifie la fiche d'une tâche.
 *
 * @param id Identifiant de la tâche.
 * @param fields Champs modifiés.
 * @param version Version chargée (409 si la tâche a changé depuis).
 * @returns La tâche à jour.
 */
export async function updateTask(id: string, fields: TaskFields, version: number): Promise<TaskDetail> {
	return (await patchJson<{ data: TaskDetail }>(`/tasks/${encodeURIComponent(id)}`, { ...fields, version })).data
}

/**
 * Attribue une tâche à des membres de l'équipe (chef de projet).
 *
 * @param id Identifiant de la tâche.
 * @param userIds Comptes assignés ; une liste vide libère la tâche.
 * @param version Version chargée (409 si la tâche a changé depuis).
 * @returns La tâche à jour.
 */
export async function assignTask(id: string, userIds: number[], version: number): Promise<TaskDetail> {
	return (await putJson<{ data: TaskDetail }>(`/tasks/${encodeURIComponent(id)}/assignees`, { user_ids: userIds, version })).data
}

/**
 * Prend une tâche libre (membre de l'équipe du test) ; 409 si un collègue
 * l'a prise entre-temps.
 *
 * @param id Identifiant de la tâche.
 * @returns La tâche à jour.
 */
export async function claimTask(id: string): Promise<TaskDetail> {
	return (await postJson<{ data: TaskDetail }>(`/tasks/${encodeURIComponent(id)}/claim`)).data
}

/**
 * Tâches ouvertes dont plus aucun assigné n'est disponible (chef de projet).
 *
 * @param testId Identifiant du test.
 * @returns Les tâches à réattribuer, dans l'ordre de leur numéro.
 */
export async function fetchUnattendedTasks(testId: string): Promise<Task[]> {
	return (await getJson<{ data: Task[] }>(`/tests/${encodeURIComponent(testId)}/unattended-tasks`)).data
}

/**
 * Tâches d'un assigné, tâches libres, ou toutes.
 *
 * @param tasks Tâches d'une phase.
 * @param filter `free` pour les tâches libres, un identifiant de compte, ou null pour toutes.
 * @returns Les tâches retenues.
 */
export function filterByAssignee(tasks: readonly Task[], filter: number | 'free' | null): Task[] {
	if (filter === null) {
		return [...tasks]
	}

	return tasks.filter((task) => filter === 'free' ? task.assignees.length === 0 : task.assignees.some((assignee) => assignee.id === filter))
}

/**
 * Fait passer une tâche à un autre statut.
 *
 * @param id Identifiant de la tâche.
 * @param status Statut visé.
 * @param reason Motif (blocage, abandon) ou commentaire (réouverture d'une tâche vérifiée).
 * @param result Résultat, pour terminer la tâche.
 * @param version Version chargée (409 si la tâche a changé depuis).
 * @returns La tâche à jour.
 */
export async function changeTaskStatus(id: string, status: TaskStatus, reason: string | null, result: TaskResult | null, version: number): Promise<TaskDetail> {
	return (await postJson<{ data: TaskDetail }>(`/tasks/${encodeURIComponent(id)}/status`, { status, reason, result, version })).data
}

/**
 * Supprime une tâche (chef de projet) ; son numéro n'est pas réattribué.
 *
 * @param id Identifiant de la tâche.
 */
export async function deleteTask(id: string): Promise<void> {
	await deleteJson(`/tasks/${encodeURIComponent(id)}`)
}

/**
 * Entités du test auxquelles une tâche peut se lier.
 *
 * @param testId Identifiant du test.
 * @returns Objectifs, objets du périmètre et vulnérabilités du test.
 */
export async function fetchLinkCandidates(testId: string): Promise<LinkCandidates> {
	const test = encodeURIComponent(testId)
	const [objectives, scopeObjects, vulnerabilities] = await Promise.all([
		getJson<{ data: Objective[] }>(`/tests/${test}/objectives`).then((response) => response.data),
		fetchAll<ScopeObject>(`/tests/${test}/scope-objects?sort=created_at&order=asc`),
		fetchAll<Vulnerability>(`/tests/${test}/vulnerabilities?sort=reference&order=asc`),
	])

	return { objectives, scopeObjects, vulnerabilities }
}
