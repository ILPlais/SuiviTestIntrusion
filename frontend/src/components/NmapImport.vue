<!--
	Import d'un fichier Nmap XML (deroulement-7, 11.08 « Nmap XML »), depuis la
	section des exécutions d'une tâche ou d'une vulnérabilité.

	- Le fichier est lu et analysé dans le navigateur (utils/nmapXml) : taille
	  bornée par l'API, aucune entité, fichier mal formé refusé. Il devient tel
	  quel le contenu chiffré de l'exécution, téléchargeable et non modifiable.
	- Version, commande, début et fin viennent du fichier. Les hôtes actifs sont
	  rapprochés des machines du périmètre par adresse IP ; les machines
	  rapprochées deviennent les cibles, et leurs ports ouverts sont proposés
	  comme services : le testeur coche ceux qu'il valide.
	- Un hôte rapproché d'une machine exclue est signalé au chef de projet ; un
	  hôte inconnu est seulement listé, son ajout au périmètre revenant au chef
	  de projet. Un même tableau réunit tous les hôtes : rapprochement, services à
	  ajouter, décision (maquette 08 de 15.01). Toutes les valeurs lues
	  s'affichent comme du texte.
	- Une fois l'exécution créée et le fichier déposé, l'import est acquis : un
	  signalement ou un service en échec est rapporté, sans tout annuler.
-->
<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	createExecution,
	createService,
	createTool,
	deleteExecution,
	reportExcludedTargets,
	saveImportedFile,
	type ExecutionFilter,
	type Tool,
} from '../api/executions'
import type { Phase } from '../api/penetrationTests'
import { fetchLinkCandidates, phaseLabel } from '../api/tasks'
import { formatDateTime } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'
import { matchScan, NmapImportError, parseNmapXml, type NmapMatching, type NmapPort, type NmapScan } from '../utils/nmapXml'
import { formatSize } from '../utils/sizes'
import ActionIcon from './ActionIcon.vue'
import NfIcon from './NfIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Catalogue d'outils (Nmap y est cherché par son nom). */
	tools: Tool[]
	/** Phases du test. */
	phases: Phase[]
	/** Entité dont on montre les exécutions (tâche ou vulnérabilité liée). */
	filter: ExecutionFilter
	/** Phase proposée (celle de la tâche). */
	defaultPhaseId?: string | null
	/** Taille maximale d'un fichier importé, en octets. */
	maxSize: number
	/** Préfixe des identifiants HTML, unique dans la page. */
	idPrefix: string
}>()

const emit = defineEmits<{
	/** Exécution importée : la liste est à relire. */
	imported: [reference: string, warning: string]
	/** Import abandonné. */
	cancel: []
}>()

const { t, locale } = useI18n()

const file = ref<File | null>(null)
const scan = ref<NmapScan | null>(null)
const matching = ref<NmapMatching | null>(null)
const phaseId = ref(props.defaultPhaseId ?? props.phases.find((phase) => phase.active)?.id ?? '')
/** Services validés, par clé `machine/protocole/port`. */
const accepted = ref<string[]>([])
const busy = ref(false)
const error = ref<string | null>(null)

/** Machines exclues touchées par le balayage. */
const excluded = computed(() => matching.value?.matched.filter((match) => !match.host.included) ?? [])

/**
 * Clé d'un service proposé.
 *
 * @param hostId Machine du service.
 * @param protocol Protocole.
 * @param port Port.
 * @returns La clé.
 */
function serviceKey(hostId: string, protocol: string, port: number): string {
	return `${hostId}/${protocol}/${port}`
}

/**
 * Port ouvert en clair, avec ce que Nmap en a reconnu.
 *
 * @param port Port lu dans le fichier.
 * @returns « 22/tcp ssh OpenSSH », par exemple.
 */
function portLabel(port: NmapPort): string {
	return [`${port.port}/${port.protocol}`, port.name, port.version].filter((part) => part !== null).join(' ')
}

/**
 * Date affichée dans le fuseau du navigateur.
 *
 * @param iso Date ISO 8601, ou null.
 * @returns La date, ou un tiret.
 */
function when(iso: string | null): string {
	return iso === null ? '—' : (formatDateTime(iso, locale.value) ?? iso)
}

/**
 * Lit et analyse le fichier choisi, puis le rapproche du périmètre.
 *
 * @param event Changement du champ de fichier.
 */
async function choose(event: Event): Promise<void> {
	const chosen = (event.target as HTMLInputElement).files?.[0] ?? null
	file.value = null
	scan.value = null
	matching.value = null
	error.value = null
	if (chosen === null) {
		return
	}
	if (chosen.size > props.maxSize) {
		error.value = t('nmap.tooLarge', { max: formatSize(props.maxSize, locale.value) })
		return
	}
	busy.value = true
	try {
		const parsed = parseNmapXml(await chosen.text())
		const candidates = await fetchLinkCandidates(props.testId)
		matching.value = matchScan(parsed, candidates.scopeObjects)
		// Services proposés cochés d'emblée sur les machines incluses ; le testeur décoche.
		accepted.value = matching.value.matched
			.filter((match) => match.host.included)
			.flatMap((match) => match.newPorts.map((port) => serviceKey(match.host.id, port.protocol, port.port)))
		scan.value = parsed
		file.value = chosen
	} catch (caught) {
		error.value = caught instanceof NmapImportError ? t(`nmap.errors.${caught.reason}`) : t('nmap.failed')
	} finally {
		busy.value = false
	}
}

/**
 * Outil Nmap du catalogue, ajouté s'il en a été retiré.
 *
 * @returns L'outil.
 */
async function nmapTool(): Promise<Tool> {
	return props.tools.find((tool) => tool.name.toLowerCase() === 'nmap')
		?? await createTool(props.testId, { name: 'Nmap', url: 'https://nmap.org/', command_language: 'bash', output_language: 'xml' })
}

/** Crée l'exécution, dépose le fichier chiffré, puis les services validés et le signalement. */
async function confirm(): Promise<void> {
	if (file.value === null || scan.value === null || matching.value === null || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	const current = { file: file.value, scan: scan.value, matching: matching.value }
	try {
		const tool = await nmapTool()
		const execution = await createExecution(props.testId, {
			tool_id: tool.id,
			tool_version: current.scan.version?.slice(0, 100) ?? null,
			phase_id: phaseId.value,
			started_at: current.scan.startedAt ?? new Date().toISOString(),
			ended_at: current.scan.endedAt,
			command_language: 'bash',
			output_language: 'xml',
			origin: 'import',
			import_format: 'nmap_xml',
			import_name: current.file.name.slice(0, 255),
			task_ids: props.filter.task_id === undefined ? [] : [props.filter.task_id],
			vulnerability_ids: props.filter.vulnerability_id === undefined ? [] : [props.filter.vulnerability_id],
			scope_object_ids: current.matching.matched.map((match) => match.host.id),
		})
		try {
			await saveImportedFile(execution, props.testId, current.file)
		} catch (caught) {
			// Pas d'exécution vide : elle est retirée si le fichier n'a pas pu être déposé.
			await deleteExecution(execution.id).catch(() => null)
			throw caught
		}
		// L'exécution existe : la suite ne l'annule plus. Le signalement passe
		// d'abord, puis chaque service est créé à part ; les échecs sont comptés.
		const warnings: string[] = []
		if (excluded.value.length > 0) {
			await reportExcludedTargets(execution.id, excluded.value.map((match) => match.host.id))
				.catch(() => warnings.push(t('nmap.reportFailed')))
		}
		let failed = 0
		for (const match of current.matching.matched) {
			for (const port of match.newPorts) {
				if (accepted.value.includes(serviceKey(match.host.id, port.protocol, port.port))) {
					await createService(props.testId, match.host.id, port).catch(() => {
						failed++
					})
				}
			}
		}
		if (failed > 0) {
			warnings.push(t('nmap.servicesFailed', { count: failed }))
		}
		emit('imported', execution.reference, warnings.join(' '))
	} catch (caught) {
		error.value = caught instanceof ApiError && caught.status === 422 ? caught.firstMessage() : t('nmap.failed')
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<form
		v-focus-first
		class="nmap-import"
		@submit.prevent="confirm"
	>
		<fieldset>
			<legend>{{ t('nmap.title') }}</legend>
			<label :for="`${idPrefix}-fichier`">{{ t('nmap.file', { max: formatSize(maxSize, locale) }) }}</label>
			<input
				:id="`${idPrefix}-fichier`"
				type="file"
				accept=".xml,application/xml,text/xml"
				:disabled="busy"
				@change="choose"
			>
			<template v-if="scan && matching">
				<dl>
					<dt>{{ t('nmap.version') }}</dt>
					<dd>{{ scan.version ?? '—' }}</dd>
					<dt>{{ t('nmap.command') }}</dt>
					<dd><code>{{ scan.command ?? '—' }}</code></dd>
					<dt>{{ t('nmap.period') }}</dt>
					<dd>{{ t('executions.periodValue', { start: when(scan.startedAt), end: when(scan.endedAt) }) }}</dd>
				</dl>
				<label :for="`${idPrefix}-phase`">{{ t('executions.phase') }}</label>
				<select
					:id="`${idPrefix}-phase`"
					v-model="phaseId"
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

				<p
					v-if="excluded.length > 0"
					class="warn nmap-warning"
					role="alert"
				>
					<NfIcon name="warning" />{{ t('nmap.excludedWarning', { targets: excluded.map((match) => match.host.label).join(', ') }) }}
				</p>
				<p v-if="matching.matched.length === 0">
					{{ t('nmap.noMatch') }}
				</p>
				<table v-if="matching.matched.length + matching.unknown.length > 0">
					<caption>
						{{ t('nmap.matched', { count: matching.matched.length }) }}<template v-if="matching.unknown.length > 0">
							· {{ t('nmap.unknown', { count: matching.unknown.length }) }}
						</template>
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{{ t('nmap.columns.host') }}
							</th>
							<th scope="col">
								{{ t('nmap.columns.match') }}
							</th>
							<th scope="col">
								{{ t('nmap.columns.services') }}
							</th>
							<th scope="col">
								{{ t('nmap.columns.decision') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="match in matching.matched"
							:key="match.host.id"
						>
							<th scope="row">
								{{ match.scanned.addresses.join(', ') }}
								<small
									v-if="match.scanned.hostname"
									class="nmap-hostname"
								>({{ match.scanned.hostname }})</small>
							</th>
							<td>
								<span
									class="tag"
									:class="match.host.included ? 'tag-green' : 'tag-red'"
								>{{ match.host.included ? match.host.label : t('nmap.excludedTag', { label: match.host.label }) }}</span>
							</td>
							<td>
								<div
									v-if="match.newPorts.length > 0"
									class="checks-column"
								>
									<label
										v-for="port in match.newPorts"
										:key="serviceKey(match.host.id, port.protocol, port.port)"
									>
										<input
											v-model="accepted"
											type="checkbox"
											:value="serviceKey(match.host.id, port.protocol, port.port)"
										>
										{{ portLabel(port) }}
									</label>
								</div>
								<template v-else>
									{{ t('nmap.noNewService') }}
								</template>
							</td>
							<td>{{ match.host.included ? t('nmap.decisions.target') : t('nmap.decisions.reported') }}</td>
						</tr>
						<tr
							v-for="(host, index) in matching.unknown"
							:key="`inconnu-${index}`"
						>
							<th scope="row">
								{{ host.addresses.join(', ') }}
								<small
									v-if="host.hostname"
									class="nmap-hostname"
								>({{ host.hostname }})</small>
							</th>
							<td>
								<span class="tag tag-yellow">{{ t('nmap.unknownTag') }}</span>
							</td>
							<td>{{ host.ports.map(portLabel).join(', ') || '—' }}</td>
							<td>{{ t('nmap.decisions.ignored') }}</td>
						</tr>
					</tbody>
				</table>
			</template>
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
				:disabled="busy || scan === null || phaseId === ''"
			>
				<ActionIcon
					name="upload"
					:busy="busy"
				/>{{ t('nmap.import') }}
			</button>
			<button
				type="button"
				class="quiet"
				:disabled="busy"
				@click="emit('cancel')"
			>
				<ActionIcon name="cancel" />{{ t('common.cancel') }}
			</button>
		</div>
	</form>
</template>

<style scoped>
/* Les formulaires alignent leurs blocs à gauche : celui-ci prend la largeur du cadre. */
.nmap-import fieldset {
	align-self: stretch;
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
}

/* Le cadre et l'icône portent l'alerte ; le texte garde un contraste suffisant sur ce fond. */
.nmap-warning {
	color: var(--foreground0);
}

/* Nom d'hôte lu dans le fichier : sous l'adresse, coupé au besoin (il peut être long). */
.nmap-hostname {
	display: block;
	font-weight: normal;
	overflow-wrap: anywhere;
}
</style>
