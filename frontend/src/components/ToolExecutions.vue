<!--
	Exécutions d'outils (deroulement-6, 11.08 « Outils ») d'une tâche ou d'une
	vulnérabilité : liste des métadonnées en clair, saisie, affichage coloré du
	contenu déchiffré. Réservé à l'équipe : pour le client final, l'API répond
	403 et la section ne s'affiche pas.

	- La commande et la sortie forment un contenu unique, chiffré dans le Worker
	  pour l'équipe du test et déposé dans la GED (api/executions) ; le serveur
	  ne voit jamais le clair. Une exécution dont le contenu n'a pas pu être
	  déposé est retirée aussitôt, pour ne pas laisser une exécution vide.
	- « Afficher » déchiffre le contenu (coffre déverrouillé) et le colore par
	  PrismJS (render/CodeView) ; au-delà de la taille d'affichage de l'API,
	  la sortie est tronquée et le texte complet reste téléchargeable. Le clair
	  est oublié au masquage et au verrouillage du coffre.
	- Le catalogue se complète depuis le formulaire ; la version est
	  pré-remplie par la dernière version saisie pour l'outil dans le test, la
	  phase par celle de la tâche, les langages par ceux de l'outil.
	- Un seul formulaire à la fois : la saisie s'ouvre au bas de la liste, la
	  modification juste sous l'exécution concernée, et l'import les remplace.
	- Le contenu d'une exécution importée (deroulement-7) n'est pas modifiable :
	  seuls ses métadonnées et ses liens le sont. « Importer un fichier Nmap XML »
	  ouvre l'import (NmapImport) ; à l'affichage d'un import Nmap, la commande
	  est relue dans le fichier (`nmaprun@args`).
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { NoDocumentKeyError, NoTeamKeyError } from '../api/documents'
import {
	createExecution,
	createTool,
	deleteExecution,
	downloadOutput,
	fetchExecutions,
	fetchTools,
	openExecutionContent,
	saveExecutionContent,
	updateExecution,
	type ExecutionFields,
	type ExecutionFilter,
	type Tool,
	type ToolExecution,
} from '../api/executions'
import type { Phase } from '../api/penetrationTests'
import { scopeOptions } from '../api/scope'
import { fetchLinkCandidates, phaseLabel, type LinkCandidates } from '../api/tasks'
import { CryptoError } from '../crypto'
import CodeView from '../render/CodeView.vue'
import { useAuthStore } from '../stores/auth'
import { formatDateTime, fromLocalInput, toLocalInput } from '../utils/dates'
import { truncateUtf8, type ExecutionContent } from '../utils/executionContent'
import { vFocusFirst } from '../utils/focusFirst'
import { parseNmapXml } from '../utils/nmapXml'
import ActionIcon from './ActionIcon.vue'
import CheckMenu from './CheckMenu.vue'
import LoadingThrobber from './LoadingThrobber.vue'
import NmapImport from './NmapImport.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Phases du test. */
	phases: Phase[]
	/** Entité dont on montre les exécutions. */
	filter: ExecutionFilter
	/** Vrai si l'utilisateur peut déclarer une exécution (membre de l'équipe du test). */
	canCreate: boolean
	/** Phase proposée à la saisie (celle de la tâche). */
	defaultPhaseId?: string | null
	/** Préfixe des identifiants HTML, unique dans la page. */
	idPrefix: string
	/** Niveau du titre, selon la page (4 par défaut). */
	level?: 3 | 4
}>()

const { t, locale } = useI18n()
const auth = useAuthStore()

const executions = ref<ToolExecution[]>([])
const tools = ref<Tool[]>([])
const languages = ref<string[]>([])
const displayLimit = ref(1024 * 1024)
const importMaxSize = ref(20 * 1024 * 1024)
/** Vrai pendant l'import d'un fichier Nmap XML. */
const importing = ref(false)
const loading = ref(true)
const hidden = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/** Contenus déchiffrés affichés, par exécution. */
const opened = ref<Record<string, ExecutionContent>>({})

/** Formulaire ouvert : null, nouvelle exécution, ou exécution modifiée. */
const editing = ref<'new' | ToolExecution | null>(null)
const candidates = ref<LinkCandidates | null>(null)
/** Vrai si le contenu peut être saisi dans le formulaire (saisie, contenu lisible). */
const contentEditable = ref(true)
const form = ref({
	toolId: '',
	toolVersion: '',
	phaseId: '',
	startedAt: '',
	endedAt: '',
	commandLanguage: '',
	outputLanguage: '',
	command: '',
	output: '',
	scopeObjectIds: [] as string[],
	vulnerabilityIds: [] as string[],
})
/** Contenu chargé à l'ouverture d'une modification, pour ne redéposer qu'un contenu changé. */
const initialContent = ref<ExecutionContent | null>(null)

/** Ajout d'un outil au catalogue, depuis le formulaire. */
const addingTool = ref(false)
const toolForm = ref({ name: '', url: '', commandLanguage: '', outputLanguage: '' })

/** Clé de rechargement : le test et l'entité. */
const key = computed(() => `${props.testId}/${JSON.stringify(props.filter)}`)

// Le clair ne survit pas au verrouillage du coffre.
watch(() => auth.vaultUnlocked, (unlocked) => {
	if (!unlocked) {
		opened.value = {}
		closeForm()
	}
})

/** Ferme le formulaire et oublie le clair qu'il contenait. */
function closeForm(): void {
	editing.value = null
	initialContent.value = null
	form.value.command = ''
	form.value.output = ''
	discardTool()
}

/** Abandonne la saisie, avec le message d'erreur qui la concernait. */
function cancelForm(): void {
	closeForm()
	error.value = null
}

/**
 * Place du formulaire : sous l'exécution modifiée, ou au bas de la liste pour
 * une nouvelle exécution.
 *
 * @param execution Exécution de la ligne, ou null pour la dernière ligne.
 * @returns Vrai si le formulaire ouvert suit cette ligne.
 */
function formFollows(execution: ToolExecution | null): boolean {
	if (editing.value === null || editing.value === 'new') {
		return execution === null && editing.value === 'new'
	}

	return editing.value.id === execution?.id
}

/** Referme l'ajout d'un outil et oublie sa saisie. */
function discardTool(): void {
	addingTool.value = false
	toolForm.value = { name: '', url: '', commandLanguage: '', outputLanguage: '' }
}

/** Ouvre ou referme l'ajout d'un outil au catalogue. */
function toggleTool(): void {
	if (addingTool.value) {
		discardTool()
	} else {
		addingTool.value = true
	}
}

/**
 * Nom affiché d'une phase du test.
 *
 * @param id Identifiant de la phase.
 * @returns Le nom de la phase, ou un tiret si elle est inconnue.
 */
function phaseName(id: string): string {
	const phase = props.phases.find((candidate) => candidate.id === id)

	return phase ? phaseLabel(phase, t) : '—'
}

/**
 * Date et heure affichées dans le fuseau du navigateur.
 *
 * @param iso Date ISO 8601, ou null.
 * @returns La date affichée, ou un tiret.
 */
function when(iso: string | null): string {
	return iso === null ? '—' : (formatDateTime(iso, locale.value) ?? iso)
}

/**
 * Titre d'une exécution : référence, outil et version.
 *
 * @param execution Exécution.
 * @returns Le titre affiché.
 */
function heading(execution: ToolExecution): string {
	const tool = execution.tool_version === null ? execution.tool.name : `${execution.tool.name} ${execution.tool_version}`

	return t('executions.heading', { reference: execution.reference, tool })
}

/**
 * Message d'une erreur d'écriture ou de lecture.
 *
 * @param caught Erreur levée.
 * @returns Le message à afficher.
 */
function failure(caught: unknown): string {
	if (caught instanceof NoTeamKeyError) {
		return t('documents.noTeamKey')
	}
	if (caught instanceof NoDocumentKeyError) {
		return t('documents.noKey')
	}
	if (caught instanceof CryptoError && ['locked', 'integrity', 'no_key', 'unsupported'].includes(caught.reason)) {
		return t(`documents.openErrors.${caught.reason}`)
	}
	if (caught instanceof ApiError && caught.status === 403) {
		return t('executions.forbidden')
	}
	if (caught instanceof ApiError && caught.status === 422) {
		return caught.firstMessage()
	}

	return t('executions.failed')
}

/** Charge le catalogue et les exécutions de l'entité courante. */
async function load(): Promise<void> {
	const requested = key.value
	loading.value = true
	error.value = null
	try {
		const [catalogue, list] = await Promise.all([fetchTools(props.testId), fetchExecutions(props.testId, props.filter)])
		if (requested !== key.value) {
			return
		}
		tools.value = catalogue.tools
		languages.value = catalogue.languages
		importMaxSize.value = catalogue.importMaxSize
		displayLimit.value = list.displayLimit
		executions.value = list.executions
		hidden.value = false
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
	opened.value = {}
	closeForm()
	importing.value = false
	void load()
}, { immediate: true })

/**
 * Pré-remplit la version et les langages à partir de l'outil choisi.
 *
 * @param toolId Outil choisi.
 */
function applyTool(toolId: string): void {
	const tool = tools.value.find((candidate) => candidate.id === toolId)
	if (tool === undefined || editing.value !== 'new') {
		return
	}
	form.value.toolVersion = tool.last_version ?? ''
	form.value.commandLanguage = tool.command_language ?? ''
	form.value.outputLanguage = tool.output_language ?? ''
}

/** Charge les entités à lier (cibles, vulnérabilités), une fois par formulaire. */
async function loadCandidates(): Promise<void> {
	if (candidates.value === null) {
		candidates.value = await fetchLinkCandidates(props.testId).catch(() => null)
	}
}

/** Ouvre l'import d'un fichier Nmap XML. */
function startImport(): void {
	importing.value = true
	error.value = null
	message.value = null
}

/** Ouvre le formulaire d'une nouvelle exécution. */
function startCreate(): void {
	const now = new Date().toISOString()
	editing.value = 'new'
	error.value = null
	contentEditable.value = true
	initialContent.value = null
	form.value = {
		toolId: '',
		toolVersion: '',
		phaseId: props.defaultPhaseId ?? props.phases.find((phase) => phase.active)?.id ?? '',
		startedAt: toLocalInput(now),
		endedAt: '',
		commandLanguage: '',
		outputLanguage: '',
		command: '',
		output: '',
		scopeObjectIds: [],
		vulnerabilityIds: props.filter.vulnerability_id === undefined ? [] : [props.filter.vulnerability_id],
	}
	message.value = null
	void loadCandidates()
}

/**
 * Ouvre la modification d'une exécution ; son contenu est déchiffré pour
 * être modifié, sauf pour une exécution importée ou sans clé.
 *
 * @param execution Exécution modifiée.
 */
async function startEdit(execution: ToolExecution): Promise<void> {
	importing.value = false
	discardTool()
	editing.value = execution
	error.value = null
	message.value = null
	initialContent.value = null
	contentEditable.value = execution.origin === 'entry' && (execution.content === null || execution.content.has_key)
	form.value = {
		toolId: execution.tool.id,
		toolVersion: execution.tool_version ?? '',
		phaseId: execution.phase_id,
		startedAt: toLocalInput(execution.started_at),
		endedAt: toLocalInput(execution.ended_at),
		commandLanguage: execution.command_language ?? '',
		outputLanguage: execution.output_language ?? '',
		command: '',
		output: '',
		scopeObjectIds: execution.scope_objects.map((object) => object.id),
		vulnerabilityIds: execution.vulnerabilities.map((vulnerability) => vulnerability.id),
	}
	void loadCandidates()
	if (contentEditable.value && execution.content !== null) {
		busy.value = true
		try {
			const content = await openExecutionContent(execution.content.document_id)
			initialContent.value = { command: content.command, output: content.output }
			form.value.command = content.command ?? ''
			form.value.output = content.output
		} catch (caught) {
			contentEditable.value = false
			error.value = failure(caught)
		} finally {
			busy.value = false
		}
	}
}

/**
 * Champs envoyés à l'API, depuis le formulaire.
 *
 * @returns Les métadonnées et les liens saisis.
 */
function fields(): ExecutionFields {
	return {
		tool_id: form.value.toolId,
		tool_version: form.value.toolVersion.trim() === '' ? null : form.value.toolVersion.trim(),
		phase_id: form.value.phaseId,
		started_at: fromLocalInput(form.value.startedAt) ?? undefined,
		ended_at: fromLocalInput(form.value.endedAt),
		command_language: form.value.commandLanguage === '' ? null : form.value.commandLanguage,
		output_language: form.value.outputLanguage === '' ? null : form.value.outputLanguage,
		scope_object_ids: form.value.scopeObjectIds,
		vulnerability_ids: form.value.vulnerabilityIds,
	}
}

/** Enregistre le formulaire : métadonnées, puis contenu chiffré s'il a changé. */
async function save(): Promise<void> {
	const target = editing.value
	if (target === null || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	message.value = null
	const content: ExecutionContent = { command: form.value.command === '' ? null : form.value.command, output: form.value.output }
	try {
		if (target === 'new') {
			const created = await createExecution(props.testId, {
				...fields(),
				task_ids: props.filter.task_id === undefined ? [] : [props.filter.task_id],
			})
			try {
				await saveExecutionContent(created, props.testId, content)
			} catch (caught) {
				// Pas d'exécution vide : elle est retirée si son contenu n'a pas pu être déposé.
				await deleteExecution(created.id).catch(() => null)
				throw caught
			}
		} else {
			const updated = await updateExecution(target.id, fields())
			const changed = initialContent.value === null
				? content.output !== '' || content.command !== null
				: content.output !== initialContent.value.output || content.command !== initialContent.value.command
			if (contentEditable.value && changed) {
				await saveExecutionContent(updated, props.testId, content)
			}
			delete opened.value[target.id]
		}
		closeForm()
		message.value = t('executions.saved')
		await load()
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/** Ajoute l'outil saisi au catalogue et le choisit. */
async function saveTool(): Promise<void> {
	if (toolForm.value.name.trim() === '' || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	try {
		const tool = await createTool(props.testId, {
			name: toolForm.value.name.trim(),
			url: toolForm.value.url.trim() === '' ? null : toolForm.value.url.trim(),
			command_language: toolForm.value.commandLanguage === '' ? null : toolForm.value.commandLanguage,
			output_language: toolForm.value.outputLanguage === '' ? null : toolForm.value.outputLanguage,
		})
		tools.value = [...tools.value, tool].sort((a, b) => a.name.localeCompare(b.name))
		form.value.toolId = tool.id
		applyTool(tool.id)
		discardTool()
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/**
 * Déchiffre et affiche le contenu d'une exécution, ou le masque.
 *
 * @param execution Exécution concernée.
 */
async function toggleContent(execution: ToolExecution): Promise<void> {
	if (opened.value[execution.id] !== undefined) {
		delete opened.value[execution.id]
		return
	}
	if (execution.content === null || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	try {
		const content = await openExecutionContent(execution.content.document_id)
		opened.value[execution.id] = { command: content.command ?? importedCommand(execution, content.output), output: content.output }
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/**
 * Commande d'une exécution importée de Nmap, relue dans le fichier ; null si
 * le fichier ne se relit pas ou pour un autre format.
 *
 * @param execution Exécution affichée.
 * @param output Fichier déchiffré.
 * @returns La commande, ou null.
 */
function importedCommand(execution: ToolExecution, output: string): string | null {
	if (execution.origin !== 'import' || execution.import_format !== 'nmap_xml') {
		return null
	}
	try {
		return parseNmapXml(output).command
	} catch {
		return null
	}
}

/**
 * Exécution importée : la liste est relue.
 *
 * @param reference Référence de l'exécution créée.
 * @param warning Échecs partiels (signalement, services), ou chaîne vide.
 */
async function onImported(reference: string, warning: string): Promise<void> {
	importing.value = false
	await load()
	message.value = `${t('nmap.imported', { reference })} ${warning}`.trim()
}

/**
 * Sortie affichée : tronquée au-delà de la taille d'affichage.
 *
 * @param output Sortie déchiffrée.
 * @returns Le texte affiché et l'indication d'une troncature.
 */
function shown(output: string): { text: string, truncated: boolean } {
	return truncateUtf8(output, displayLimit.value)
}

/**
 * Supprime une exécution, après confirmation.
 *
 * @param execution Exécution supprimée.
 */
async function remove(execution: ToolExecution): Promise<void> {
	if (busy.value || !globalThis.confirm(t('executions.confirmDelete', { reference: execution.reference }))) {
		return
	}
	busy.value = true
	error.value = null
	try {
		await deleteExecution(execution.id)
		delete opened.value[execution.id]
		if (formFollows(execution)) {
			closeForm()
		}
		executions.value = executions.value.filter((candidate) => candidate.id !== execution.id)
		message.value = t('executions.deleted', { reference: execution.reference })
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}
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
			{{ t('executions.title') }}
		</component>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<template v-else>
			<p
				v-if="error && editing === null"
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
			<p v-if="executions.length === 0">
				{{ t('executions.none') }}
			</p>
			<!-- Une dernière ligne sans exécution porte la saisie d'une nouvelle : le même formulaire suit l'exécution modifiée. -->
			<template
				v-for="execution in [...executions, null]"
				:key="execution?.id ?? 'new'"
			>
				<article
					v-if="execution !== null"
					class="execution"
					:aria-labelledby="`${idPrefix}-${execution.id}`"
				>
					<component
						:is="`h${(level ?? 4) + 1}`"
						:id="`${idPrefix}-${execution.id}`"
					>
						{{ heading(execution) }}
					</component>
					<dl>
						<dt>{{ t('executions.author') }}</dt>
						<dd>{{ execution.author ?? t('executions.unknownAuthor') }}</dd>
						<dt>{{ t('executions.period') }}</dt>
						<dd>{{ t('executions.periodValue', { start: when(execution.started_at), end: when(execution.ended_at) }) }}</dd>
						<dt>{{ t('executions.phase') }}</dt>
						<dd>{{ phaseName(execution.phase_id) }}</dd>
						<dt>{{ t('executions.origin') }}</dt>
						<dd>
							{{ execution.origin === 'import' ? t('executions.imported', { name: execution.import_name ?? '' }) : t('executions.entered') }}
						</dd>
						<template v-if="execution.scope_objects.length > 0">
							<dt>{{ t('executions.targets') }}</dt>
							<dd>{{ execution.scope_objects.map((object) => object.label).join(', ') }}</dd>
						</template>
						<template v-if="execution.vulnerabilities.length > 0">
							<dt>{{ t('executions.vulnerabilities') }}</dt>
							<dd>{{ execution.vulnerabilities.map((vulnerability) => vulnerability.reference ?? vulnerability.title).join(', ') }}</dd>
						</template>
						<template v-if="execution.tasks.length > 0">
							<dt>{{ t('executions.tasks') }}</dt>
							<dd>{{ execution.tasks.map((task) => task.reference).join(', ') }}</dd>
						</template>
					</dl>
					<div class="toolbar execution-actions">
						<button
							v-if="execution.content !== null"
							type="button"
							class="quiet"
							:disabled="busy"
							:aria-pressed="opened[execution.id] !== undefined"
							@click="toggleContent(execution)"
						>
							<ActionIcon
								name="preview"
								:busy="busy"
							/>{{ opened[execution.id] === undefined ? t('executions.show') : t('executions.hide') }}
							<span class="visually-hidden">{{ t('executions.of', { reference: execution.reference }) }}</span>
						</button>
						<span v-else>{{ t('executions.noContent') }}</span>
						<button
							v-if="opened[execution.id] !== undefined"
							type="button"
							class="quiet"
							@click="downloadOutput(execution, opened[execution.id]?.output ?? '')"
						>
							<ActionIcon name="save" />{{ t('executions.download') }}
							<span class="visually-hidden">{{ t('executions.of', { reference: execution.reference }) }}</span>
						</button>
						<template v-if="execution.can_edit">
							<button
								type="button"
								class="quiet"
								:disabled="busy || importing"
								@click="startEdit(execution)"
							>
								<ActionIcon name="edit" />{{ t('executions.edit') }}
								<span class="visually-hidden">{{ t('executions.of', { reference: execution.reference }) }}</span>
							</button>
							<button
								type="button"
								class="danger"
								:disabled="busy"
								@click="remove(execution)"
							>
								<ActionIcon name="delete" />{{ t('executions.delete') }}
								<span class="visually-hidden">{{ t('executions.of', { reference: execution.reference }) }}</span>
							</button>
						</template>
					</div>
					<template v-if="opened[execution.id] !== undefined">
						<template v-if="opened[execution.id]?.command">
							<p class="execution-part">
								<strong>{{ t('executions.commandHeading') }}</strong>
								<small>{{ execution.command_language ?? t('executions.plainText') }}</small>
							</p>
							<CodeView
								:code="shown(opened[execution.id]?.command ?? '').text"
								:language="execution.command_language"
								:label="t('executions.commandOf', { reference: execution.reference })"
							/>
						</template>
						<p class="execution-part">
							<strong>{{ t('executions.output') }}</strong>
							<small>{{ execution.output_language ?? t('executions.plainText') }}</small>
						</p>
						<CodeView
							:code="shown(opened[execution.id]?.output ?? '').text"
							:language="execution.output_language"
							:label="t('executions.outputOf', { reference: execution.reference })"
						/>
						<p v-if="shown(opened[execution.id]?.output ?? '').truncated">
							{{ t('executions.truncated') }}
						</p>
					</template>
				</article>

				<form
					v-if="formFollows(execution)"
					v-focus-first
					class="execution-form"
					@submit.prevent="save"
				>
					<fieldset>
						<legend>{{ execution === null ? t('executions.new') : t('executions.editOf', { reference: execution.reference }) }}</legend>
						<div class="grid-2">
							<div>
								<label :for="`${idPrefix}-outil`">{{ t('executions.tool') }}</label>
								<select
									:id="`${idPrefix}-outil`"
									v-model="form.toolId"
									required
									@change="applyTool(form.toolId)"
								>
									<option
										value=""
										disabled
									>
										{{ t('executions.chooseTool') }}
									</option>
									<option
										v-for="tool in tools"
										:key="tool.id"
										:value="tool.id"
									>
										{{ tool.name }}
									</option>
								</select>
								<button
									type="button"
									class="link-button"
									:aria-expanded="addingTool"
									@click="toggleTool"
								>
									{{ t('executions.addTool') }}
								</button>
							</div>
							<div>
								<label :for="`${idPrefix}-version`">{{ t('executions.version') }}</label>
								<input
									:id="`${idPrefix}-version`"
									v-model="form.toolVersion"
									maxlength="100"
								>
							</div>
						</div>
						<div
							v-if="addingTool"
							v-focus-first
							class="tool-form"
						>
							<div class="grid-2">
								<div>
									<label :for="`${idPrefix}-outil-nom`">{{ t('executions.toolName') }}</label>
									<input
										:id="`${idPrefix}-outil-nom`"
										v-model="toolForm.name"
										maxlength="100"
										@keydown.enter.prevent="saveTool"
									>
								</div>
								<div>
									<label :for="`${idPrefix}-outil-lien`">{{ t('executions.toolUrl') }}</label>
									<input
										:id="`${idPrefix}-outil-lien`"
										v-model="toolForm.url"
										type="url"
										maxlength="2048"
										@keydown.enter.prevent="saveTool"
									>
								</div>
								<div>
									<label :for="`${idPrefix}-outil-langage-commande`">{{ t('executions.toolCommandLanguage') }}</label>
									<select
										:id="`${idPrefix}-outil-langage-commande`"
										v-model="toolForm.commandLanguage"
									>
										<option value="">
											{{ t('executions.plainText') }}
										</option>
										<option
											v-for="language in languages"
											:key="language"
											:value="language"
										>
											{{ language }}
										</option>
									</select>
								</div>
								<div>
									<label :for="`${idPrefix}-outil-langage-sortie`">{{ t('executions.toolOutputLanguage') }}</label>
									<select
										:id="`${idPrefix}-outil-langage-sortie`"
										v-model="toolForm.outputLanguage"
									>
										<option value="">
											{{ t('executions.plainText') }}
										</option>
										<option
											v-for="language in languages"
											:key="language"
											:value="language"
										>
											{{ language }}
										</option>
									</select>
								</div>
							</div>
							<button
								type="button"
								class="quiet"
								:disabled="busy || toolForm.name.trim() === ''"
								@click="saveTool"
							>
								<ActionIcon name="save" />{{ t('executions.saveTool') }}
							</button>
						</div>

						<label :for="`${idPrefix}-phase`">{{ t('executions.phase') }}</label>
						<select
							:id="`${idPrefix}-phase`"
							v-model="form.phaseId"
							required
						>
							<option
								v-for="phase in phases"
								:key="phase.id"
								:value="phase.id"
							>
								{{ phase.position }}. {{ phaseLabel(phase, t) }}
							</option>
						</select>
						<div class="grid-2">
							<div>
								<label :for="`${idPrefix}-debut`">{{ t('executions.startedAt') }}</label>
								<input
									:id="`${idPrefix}-debut`"
									v-model="form.startedAt"
									type="datetime-local"
									required
								>
							</div>
							<div>
								<label :for="`${idPrefix}-fin`">{{ t('executions.endedAt') }}</label>
								<input
									:id="`${idPrefix}-fin`"
									v-model="form.endedAt"
									type="datetime-local"
								>
							</div>
						</div>

						<!-- Chaque texte prend toute la largeur ; son langage se choisit sur la ligne de son libellé. -->
						<div class="toolbar">
							<label
								v-if="contentEditable"
								:for="`${idPrefix}-commande`"
							><strong>{{ t('executions.command') }}</strong></label>
							<span
								v-if="contentEditable"
								class="spacer"
							/>
							<label :for="`${idPrefix}-langage-commande`">{{ t('executions.commandLanguage') }}</label>
							<select
								:id="`${idPrefix}-langage-commande`"
								v-model="form.commandLanguage"
								class="execution-language"
							>
								<option value="">
									{{ t('executions.plainText') }}
								</option>
								<option
									v-for="language in languages"
									:key="language"
									:value="language"
								>
									{{ language }}
								</option>
							</select>
						</div>
						<textarea
							v-if="contentEditable"
							:id="`${idPrefix}-commande`"
							v-model="form.command"
							rows="3"
							spellcheck="false"
							autocomplete="off"
						/>
						<div class="toolbar">
							<label
								v-if="contentEditable"
								:for="`${idPrefix}-sortie`"
							><strong>{{ t('executions.output') }}</strong></label>
							<span
								v-if="contentEditable"
								class="spacer"
							/>
							<label :for="`${idPrefix}-langage-sortie`">{{ t('executions.outputLanguage') }}</label>
							<select
								:id="`${idPrefix}-langage-sortie`"
								v-model="form.outputLanguage"
								class="execution-language"
							>
								<option value="">
									{{ t('executions.plainText') }}
								</option>
								<option
									v-for="language in languages"
									:key="language"
									:value="language"
								>
									{{ language }}
								</option>
							</select>
						</div>
						<template v-if="contentEditable">
							<textarea
								:id="`${idPrefix}-sortie`"
								v-model="form.output"
								rows="10"
								spellcheck="false"
								autocomplete="off"
							/>
							<small>{{ t('executions.encryptedForTeam') }}</small>
						</template>
						<p v-else>
							{{ t('executions.contentLocked') }}
						</p>

						<div
							v-if="candidates !== null"
							class="grid-2"
						>
							<CheckMenu
								:id="`${idPrefix}-cibles`"
								v-model="form.scopeObjectIds"
								:label="t('executions.targets')"
								:options="scopeOptions(candidates.scopeObjects, t)"
							/>
							<CheckMenu
								:id="`${idPrefix}-vulnerabilites`"
								v-model="form.vulnerabilityIds"
								:label="t('executions.vulnerabilities')"
								:options="candidates.vulnerabilities.map((vulnerability) => ({ value: vulnerability.id, label: `${vulnerability.reference} ${vulnerability.title}`, short: vulnerability.reference }))"
							/>
						</div>
					</fieldset>
					<p
						v-if="error"
						role="alert"
					>
						{{ error }}
					</p>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="busy || form.toolId === '' || form.phaseId === '' || form.startedAt === ''"
						>
							<ActionIcon
								name="save"
								:busy="busy"
							/>{{ t('executions.save') }}
						</button>
						<button
							type="button"
							class="quiet"
							:disabled="busy"
							@click="cancelForm"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>
			</template>

			<p v-if="!canCreate">
				<small>{{ t('executions.teamOnly') }}</small>
			</p>
			<div
				v-if="canCreate && editing === null && !importing"
				class="toolbar"
			>
				<button
					type="button"
					:disabled="busy"
					@click="startCreate"
				>
					<ActionIcon name="create" />{{ t('executions.new') }}
				</button>
				<button
					type="button"
					class="quiet"
					:disabled="busy"
					@click="startImport"
				>
					<ActionIcon name="upload" />{{ t('nmap.open') }}
				</button>
			</div>
			<NmapImport
				v-if="importing"
				:test-id="testId"
				:tools="tools"
				:phases="phases"
				:filter="filter"
				:default-phase-id="defaultPhaseId"
				:max-size="importMaxSize"
				:id-prefix="`${idPrefix}-nmap`"
				@imported="onImported"
				@cancel="importing = false"
			/>
		</template>
	</section>
</template>

<style scoped>
/* Métadonnées, actions et contenu d'une exécution : blocs détachés, exécutions séparées. */
.execution {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
	min-width: 0;
	margin-block-end: 0.5lh;
}

/* Titre d'un bloc de code : « Commande », « Sortie », et son langage. */
.execution-part {
	display: flex;
	align-items: baseline;
	gap: 1ch;
}

.execution-form fieldset,
.tool-form {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
}

/* Les formulaires alignent leurs blocs à gauche : celui-ci prend la largeur du cadre. */
.execution-form fieldset {
	align-self: stretch;
}

.execution-form textarea {
	width: 100%;
}

/* Ajout d'un outil : retrait et filet, pour le distinguer des champs de l'exécution. */
.tool-form {
	padding-inline-start: 1.5ch;
	border-inline-start: 2px solid var(--surface1);
}

.tool-form > button {
	align-self: flex-start;
}

/* « Ajouter un outil » : sur sa ligne, sous la liste des outils. */
.execution-form .link-button {
	display: flex;
	margin-block-start: 0.25lh;
}

/* Langage : sur la ligne du libellé, sans la largeur ni le décalage d'un champ ordinaire. */
.execution-form .execution-language {
	width: 18ch;
	margin-block-start: 0;
}
</style>
