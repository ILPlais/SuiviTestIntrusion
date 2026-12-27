<!--
	Périmètre réseau d'un test (engagement-4, 11.07, maquette 04 de 15.01) :
	machines et leurs services, comptes de test, inclus ou exclus avec
	commentaire et plages interdites. Lecture pour tous les membres de
	l'organisation ; ajout, modification et suppression par l'équipe du test
	(testeurs, chef de projet, administrateur).

	Mise en page de la maquette 04 (socle-9) : inclusion en badge, lignes
	exclues atténuées, contraintes et commentaire d'une machine dans une même
	colonne. Un seul formulaire est ouvert à la fois, à la demande : l'ajout
	sous les boutons de sa liste, la modification en tête de l'onglet.

	Le secret d'un compte (mot de passe, clé) est chiffré dans le navigateur
	pour l'équipe du test et rangé dans la GED, lié au compte (engagement-7,
	13.01) : le serveur ne voit jamais le clair.

	Onglets (engagement-6 et engagement-7) : « Réseau » (les objets ci-dessus),
	« Applications » et « Cloud et SaaS » quand leur sous-module est activé pour
	le test par le chef de projet (« Sous-modules… », à droite des onglets), et
	« Diagramme » (source Mermaid, générée depuis les machines déclarées). Le
	diagramme, et Mermaid avec lui, ne se charge qu'à l'ouverture de son onglet.
-->
<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, deleteJson, getJson, patchJson, postJson, putJson } from '../api/client'
import { fetchDocuments, type EvidenceDocument } from '../api/documents'
import type { PenetrationTest } from '../api/penetrationTests'
import {
	ACTIVABLE_SCOPE_MODULES,
	groupScope,
	SERVICE_PROTOCOLS,
	type ActivableScopeModule,
	type ScopeObject,
	type ServiceProtocol,
} from '../api/scope'
import AccountSecret from '../components/AccountSecret.vue'
import ActionIcon from '../components/ActionIcon.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import NetworkDiagram from '../components/NetworkDiagram.vue'
import NfIcon from '../components/NfIcon.vue'
import ScopeApplications from '../components/ScopeApplications.vue'
import ScopeCloudResources from '../components/ScopeCloudResources.vue'
import { vFocusFirst } from '../utils/focusFirst'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t } = useI18n()

/** Champs communs aux formulaires d'ajout. */
interface CommonFields {
	included: boolean
	comment: string
	constraints: string
}

/**
 * Champs communs vides : objet inclus, sans commentaire ni contrainte.
 *
 * @returns Une saisie vide.
 */
function emptyCommon(): CommonFields {
	return { included: true, comment: '', constraints: '' }
}

/** Onglets de l'écran, dans l'ordre d'affichage. */
const TABS = ['network', 'applications', 'cloud', 'diagram'] as const

/** Onglet de l'écran. */
type Tab = typeof TABS[number]

const tab = ref<Tab>('network')
/**
 * Onglets déjà ouverts : leur panneau, monté à la première ouverture (Mermaid
 * et les données ne sont chargés qu'à la demande), reste ensuite monté, si
 * bien qu'une saisie non enregistrée survit au passage par un autre onglet.
 */
const opened = ref(new Set<Tab>([tab.value]))

/**
 * Affiche un onglet et le retient comme ouvert.
 *
 * @param name Onglet choisi.
 */
function selectTab(name: Tab): void {
	tab.value = name
	opened.value.add(name)
}
const test = ref<PenetrationTest | null>(null)
const objects = ref<ScopeObject[]>([])
const loading = ref(false)
const missing = ref(false)
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)
/** Message d'erreur affiché sous les onglets. */
const errorLine = useTemplateRef<HTMLElement>('errorLine')

const hostForm = ref({ address: '', hostname: '', operating_system: '', ...emptyCommon() })
const serviceForm = ref({ parent_id: '', protocol: 'tcp' as ServiceProtocol, port: '', name: '', version: '' })
const accountForm = ref({ parent_id: '', username: '', role_description: '' })

/** Documents du test : les secrets des comptes en font partie (lien « scope_object »). */
const documents = ref<EvidenceDocument[]>([])
/** Vrai si la liste des documents n'a pas pu être lue : secrets ni affichés ni déposés. */
const secretsUnavailable = ref(false)
/** Numéro de la dernière lecture des documents : une réponse dépassée est ignorée. */
let secretsRequest = 0
/** Vrai pendant le réglage des sous-modules, ouvert à la demande par le chef de projet. */
const managingModules = ref(false)
/** Sous-modules cochés dans le formulaire du chef de projet. */
const moduleChoice = ref<ActivableScopeModule[]>([])

/** Objets ajoutés depuis l'onglet Réseau. */
type Addition = 'host' | 'service' | 'account'

/** Formulaire d'ajout ouvert, ou aucun. */
const adding = ref<Addition | null>(null)

/** Vrai si l'erreur s'affiche dans le formulaire du compte, trop loin des onglets, et non sous eux. */
const accountRefused = ref(false)
const errorInAccountForm = computed(() => accountRefused.value && tab.value === 'network' && adding.value === 'account')

/** Objet en cours de modification, et sa saisie (champs communs et détail). */
const editing = ref<ScopeObject | null>(null)
const editForm = ref<Record<string, string>>({})
const editIncluded = ref(true)

/** Libellés des champs du détail proposés à la modification, dans l'ordre d'affichage. */
const DETAIL_LABELS: Record<string, string> = {
	address: 'scope.address',
	hostname: 'scope.hostname',
	operating_system: 'scope.operatingSystem',
	port: 'scope.port',
	name: 'scope.serviceName',
	version: 'scope.version',
	username: 'scope.username',
	role_description: 'scope.roleDescription',
}

/** Périmètre regroupé : machines et leurs services, comptes, applications, ressources cloud. */
const grouped = computed(() => groupScope(objects.value))

/** Vrai si l'utilisateur peut tenir le périmètre. */
const canManage = computed(() => test.value?.can_manage_scope === true)

/** Sous-modules activés pour le test, en plus du réseau. */
const modules = computed<ActivableScopeModule[]>(() => test.value?.scope_modules ?? [])

/** Onglets affichés : Applications et Cloud seulement si leur sous-module est activé. */
const visibleTabs = computed(() => TABS.filter((name) => (name !== 'applications' && name !== 'cloud') || modules.value.includes(name)))

/** Hébergements possibles d'une application : machines, puis ressources cloud. */
const hostings = computed(() => [...grouped.value.hosts.map((entry) => entry.host), ...grouped.value.cloudResources])

/** Rattachements possibles d'un compte : machines, puis applications. */
const accountParents = computed(() => [...grouped.value.hosts.map((entry) => entry.host), ...grouped.value.applications.map((entry) => entry.application)])

/**
 * Secret de chaque compte : dernière version du document lié au compte. La GED
 * liste du plus récent au plus ancien : le premier document trouvé l'emporte.
 */
const secrets = computed(() => {
	const byAccount = new Map<string, EvidenceDocument>()
	for (const document of documents.value) {
		for (const link of document.links) {
			if (link.type === 'scope_object' && !document.superseded && !byAccount.has(link.id)) {
				byAccount.set(link.id, document)
			}
		}
	}

	return byAccount
})

/**
 * Libellé d'un onglet, avec le nombre d'objets qu'il montre.
 *
 * @param name Onglet.
 * @returns Le libellé.
 */
function tabLabel(name: Tab): string {
	switch (name) {
		case 'network':
			return t('scope.tabs.network', { count: objects.value.filter((object) => ['host', 'service', 'account'].includes(object.type)).length })
		case 'applications':
			return t('scope.tabs.applications', { count: grouped.value.applications.length })
		case 'cloud':
			return t('scope.tabs.cloud', { count: grouped.value.cloudResources.length })
		default:
			return t('scope.tabs.diagram')
	}
}

/** Champs du détail de l'objet modifié. */
const editedDetailFields = computed(() => Object.keys(DETAIL_LABELS).filter((field) => field in editForm.value))

/**
 * Texte d'un champ facultatif : null pour une saisie vide.
 *
 * @param value Saisie.
 * @returns La saisie sans espaces de bord, ou null.
 */
function optional(value: string): string | null {
	return value.trim() === '' ? null : value.trim()
}

/**
 * Charge le test puis toutes les pages de son périmètre.
 *
 * @param id Identifiant du test.
 */
async function load(id: string): Promise<void> {
	loading.value = true
	try {
		const received = (await getJson<{ data: PenetrationTest }>(`/tests/${encodeURIComponent(id)}`)).data
		const all: ScopeObject[] = []
		for (let page = 1, last = 1; page <= last; page++) {
			const response = await getJson<{ data: ScopeObject[], meta: { last_page: number } }>(
				`/tests/${encodeURIComponent(id)}/scope-objects?page=${page}&sort=created_at&order=asc`,
			)
			all.push(...response.data)
			last = response.meta.last_page
		}
		// Réponse d'un test quitté entre-temps : ignorée.
		if (id === props.id) {
			test.value = received
			objects.value = all
			moduleChoice.value = [...received.scope_modules]
		}
		await loadSecrets(id)
	} catch (caught) {
		if (id === props.id) {
			missing.value = caught instanceof ApiError && caught.status === 404
			error.value = missing.value ? null : t('auth.unexpected')
		}
	} finally {
		// Le chargement d'un test quitté ne masque pas celui du test affiché.
		if (id === props.id) {
			loading.value = false
		}
	}
}

/**
 * Charge les documents du test pour retrouver les secrets des comptes. Un
 * échec ne bloque pas le périmètre : la colonne Secret le signale, sans
 * proposer de dépôt qui doublerait un secret existant.
 *
 * @param id Identifiant du test.
 */
async function loadSecrets(id: string): Promise<void> {
	const request = ++secretsRequest
	try {
		const received = await fetchDocuments(id)
		if (id === props.id && request === secretsRequest) {
			documents.value = received
			secretsUnavailable.value = false
		}
	} catch {
		if (id === props.id && request === secretsRequest) {
			documents.value = []
			secretsUnavailable.value = true
		}
	}
}

/** Abandonne le réglage des sous-modules : les cases reviennent à l'état enregistré. */
function cancelModules(): void {
	managingModules.value = false
	moduleChoice.value = [...modules.value]
	error.value = null
}

/** Enregistre les sous-modules cochés (chef de projet), recharge le test, puis referme le réglage. */
async function saveModules(): Promise<void> {
	const chosen = ACTIVABLE_SCOPE_MODULES.filter((module) => moduleChoice.value.includes(module))
	if (await write(() => putJson(`/tests/${encodeURIComponent(props.id)}/scope-modules`, { modules: chosen }), t('scope.modules.saved'))) {
		managingModules.value = false
	}
}

/**
 * Ouvre un autre test : rien du précédent ne subsiste.
 *
 * @param id Identifiant du test.
 */
async function open(id: string): Promise<void> {
	test.value = null
	objects.value = []
	documents.value = []
	secretsUnavailable.value = false
	missing.value = false
	managingModules.value = false
	editing.value = null
	message.value = null
	cancelAdding()
	await load(id)
}

/**
 * Exécute une écriture, recharge le périmètre et annonce le résultat.
 *
 * @param request Requête d'écriture.
 * @param done Message en cas de succès.
 * @returns Vrai si l'écriture a réussi.
 */
async function write(request: () => Promise<unknown>, done: string): Promise<boolean> {
	busy.value = true
	accountRefused.value = false
	error.value = null
	message.value = null
	const id = props.id
	try {
		await request()
		// Test quitté pendant l'écriture : ni rechargement ni message sur le nouveau.
		if (id !== props.id) {
			return true
		}
		await load(id)
		message.value = done
		return true
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
		return false
	} finally {
		busy.value = false
	}
}

/**
 * Déclare un objet dans le périmètre.
 *
 * @param body Type, champs communs et détail.
 * @returns Vrai si l'objet a été ajouté.
 */
function declare(body: Record<string, unknown>): Promise<boolean> {
	return write(() => postJson(`/tests/${encodeURIComponent(props.id)}/scope-objects`, body), t('scope.created'))
}

/**
 * Ouvre un formulaire d'ajout ; une modification en cours est abandonnée.
 *
 * @param kind Objet à ajouter.
 */
function startAdding(kind: Addition): void {
	editing.value = null
	adding.value = kind
	message.value = null
	error.value = null
}

/** Referme l'ajout et oublie la saisie ; la machine et le protocole du service restent choisis. */
function closeAdding(): void {
	adding.value = null
	hostForm.value = { address: '', hostname: '', operating_system: '', ...emptyCommon() }
	serviceForm.value = { ...serviceForm.value, port: '', name: '', version: '' }
	accountForm.value = { parent_id: '', username: '', role_description: '' }
}

/** Abandonne l'ajout, avec l'erreur qu'il a pu provoquer. */
function cancelAdding(): void {
	closeAdding()
	error.value = null
}

/** Ajoute une machine, puis referme le formulaire. */
async function addHost(): Promise<void> {
	const form = hostForm.value
	const added = await declare({
		type: 'host',
		address: form.address.trim(),
		hostname: optional(form.hostname),
		operating_system: optional(form.operating_system),
		included: form.included,
		comment: optional(form.comment),
		constraints: optional(form.constraints),
	})
	if (added) {
		closeAdding()
	}
}

/** Ajoute un service à une machine, puis referme le formulaire. */
async function addService(): Promise<void> {
	const form = serviceForm.value
	const added = await declare({
		type: 'service',
		parent_id: form.parent_id,
		protocol: form.protocol,
		port: Number(form.port),
		name: optional(form.name),
		version: optional(form.version),
	})
	if (added) {
		closeAdding()
	}
}

/** Ajoute un compte de test, puis referme le formulaire. */
async function addAccount(): Promise<void> {
	const form = accountForm.value
	const added = await declare({
		type: 'account',
		parent_id: optional(form.parent_id),
		username: form.username.trim(),
		role_description: optional(form.role_description),
	})
	accountRefused.value = !added
	if (added) {
		closeAdding()
	}
}

/**
 * Inclut ou exclut un objet.
 *
 * @param object Objet visé.
 */
async function toggle(object: ScopeObject): Promise<void> {
	await write(() => patchJson(`/scope-objects/${encodeURIComponent(object.id)}`, { included: !object.included }), t('common.saved'))
}

/**
 * Ouvre la modification d'un objet, préremplie, à la place d'un ajout ouvert.
 *
 * @param object Objet à modifier.
 */
function edit(object: ScopeObject): void {
	const detail = object.host ?? object.service ?? object.account ?? {}
	const fields: Record<string, string> = {
		label: object.label,
		comment: object.comment ?? '',
		constraints: object.constraints ?? '',
	}
	for (const [key, value] of Object.entries(detail)) {
		fields[key] = value === null ? '' : String(value)
	}
	editForm.value = fields
	editIncluded.value = object.included
	adding.value = null
	editing.value = object
	message.value = null
	error.value = null
}

/** Abandonne la modification, avec l'erreur qu'elle a pu provoquer. */
function cancelEdit(): void {
	editing.value = null
	error.value = null
}

/** Enregistre la modification en cours ; un libellé vide redevient celui déduit du détail. */
async function saveEdit(): Promise<void> {
	const object = editing.value
	if (!object) {
		return
	}
	const body: Record<string, unknown> = { included: editIncluded.value }
	for (const [key, value] of Object.entries(editForm.value)) {
		if (key === 'port') {
			body[key] = Number(value)
		} else if (key === 'protocol') {
			body[key] = value
		} else {
			body[key] = optional(value)
		}
	}
	if (await write(() => patchJson(`/scope-objects/${encodeURIComponent(object.id)}`, body), t('common.saved'))) {
		editing.value = null
	}
}

/**
 * Supprime un objet après confirmation.
 *
 * @param object Objet à supprimer.
 */
async function remove(object: ScopeObject): Promise<void> {
	if (globalThis.confirm(t('scope.confirmDelete', { label: object.label }))) {
		await write(() => deleteJson(`/scope-objects/${encodeURIComponent(object.id)}`), t('scope.deleted'))
	}
}

watch(() => props.id, open, { immediate: true })

// Envoi refusé depuis le bas d'un long formulaire : le message, sous les onglets, revient à l'écran.
watch(error, () => errorLine.value?.scrollIntoView?.({ block: 'nearest' }), { flush: 'post' })

// Un sous-module désactivé emporte son onglet : retour à l'onglet Réseau.
watch(visibleTabs, (tabs) => {
	if (!tabs.includes(tab.value)) {
		selectTab('network')
	}
})

// Le formulaire de service vise toujours une machine existante : sans valeur
// présélectionnée, la liste obligatoire resterait vide et bloquerait l'envoi.
watch(() => grouped.value.hosts.map((entry) => entry.host.id), (ids) => {
	if (!ids.includes(serviceForm.value.parent_id)) {
		serviceForm.value.parent_id = ids[0] ?? ''
	}
}, { immediate: true })
</script>

<template>
	<p v-if="missing">
		{{ t('scope.notFound') }}
	</p>
	<LoadingThrobber
		v-if="loading && !test"
		:label="t('common.loading')"
		visible-label
	/>
	<div
		v-if="test"
		class="tabs-bar"
	>
		<div
			class="tabs"
			role="tablist"
			:aria-label="t('scope.tabsLabel')"
		>
			<button
				v-for="name in visibleTabs"
				:id="`perimetre-onglet-${name}`"
				:key="name"
				type="button"
				role="tab"
				:aria-selected="tab === name"
				:aria-controls="`perimetre-panneau-${name}`"
				@click="selectTab(name)"
			>
				{{ tabLabel(name) }}
			</button>
		</div>
		<button
			v-if="test.can_manage"
			type="button"
			class="quiet"
			:aria-expanded="managingModules"
			@click="managingModules ? cancelModules() : (managingModules = true)"
		>
			<ActionIcon name="scope" />{{ t('scope.openModules') }}
		</button>
	</div>
	<p
		v-if="error && !errorInAccountForm"
		ref="errorLine"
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
	<template v-if="test">
		<form
			v-if="test.can_manage && managingModules"
			v-focus-first
			@submit.prevent="saveModules"
		>
			<fieldset class="panel">
				<legend>{{ t('scope.modules.legend') }}</legend>
				<div class="checks">
					<label
						v-for="module in ACTIVABLE_SCOPE_MODULES"
						:key="module"
					>
						<input
							v-model="moduleChoice"
							type="checkbox"
							:value="module"
						> {{ t(`questionnaire.modules.${module}`) }}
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
						/>{{ t('scope.modules.save') }}
					</button>
					<button
						type="button"
						class="quiet"
						@click="cancelModules"
					>
						<ActionIcon name="cancel" />{{ t('common.cancel') }}
					</button>
				</div>
			</fieldset>
		</form>
		<div
			v-if="opened.has('applications') && modules.includes('applications')"
			v-show="tab === 'applications'"
			id="perimetre-panneau-applications"
			role="tabpanel"
			aria-labelledby="perimetre-onglet-applications"
		>
			<ScopeApplications
				:test-id="id"
				:entries="grouped.applications"
				:hostings="hostings"
				:can-manage="canManage"
				:busy="busy"
				:write="write"
			/>
		</div>
		<div
			v-if="opened.has('cloud') && modules.includes('cloud')"
			v-show="tab === 'cloud'"
			id="perimetre-panneau-cloud"
			role="tabpanel"
			aria-labelledby="perimetre-onglet-cloud"
		>
			<ScopeCloudResources
				:test-id="id"
				:resources="grouped.cloudResources"
				:can-manage="canManage"
				:busy="busy"
				:write="write"
			/>
		</div>
		<div
			v-if="opened.has('diagram')"
			v-show="tab === 'diagram'"
			id="perimetre-panneau-diagram"
			role="tabpanel"
			aria-labelledby="perimetre-onglet-diagram"
		>
			<NetworkDiagram
				:test-id="id"
				:objects="objects"
			/>
		</div>
		<div
			v-show="tab === 'network'"
			id="perimetre-panneau-network"
			role="tabpanel"
			aria-labelledby="perimetre-onglet-network"
		>
			<form
				v-if="editing"
				:key="editing.id"
				v-focus-first
				@submit.prevent="saveEdit"
			>
				<fieldset class="panel">
					<legend>{{ t('scope.editing', { label: editing.label }) }}</legend>
					<label for="perimetre-modif-libelle">{{ t('scope.label') }}</label>
					<input
						id="perimetre-modif-libelle"
						v-model="editForm.label"
						maxlength="255"
					>
					<template
						v-for="field in editedDetailFields"
						:key="field"
					>
						<label :for="`perimetre-modif-${field}`">{{ t(DETAIL_LABELS[field] ?? field) }}</label>
						<input
							:id="`perimetre-modif-${field}`"
							v-model="editForm[field]"
							:type="field === 'port' ? 'number' : 'text'"
						>
					</template>
					<label for="perimetre-modif-contraintes">{{ t('scope.constraints') }}</label>
					<textarea
						id="perimetre-modif-contraintes"
						v-model="editForm.constraints"
						maxlength="2000"
					/>
					<label for="perimetre-modif-commentaire">{{ t('scope.comment') }}</label>
					<textarea
						id="perimetre-modif-commentaire"
						v-model="editForm.comment"
						maxlength="2000"
					/>
					<label>
						<input
							v-model="editIncluded"
							type="checkbox"
						> {{ t('scope.includedField') }}
					</label>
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
							@click="cancelEdit"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</fieldset>
			</form>
			<section
				class="scope-section"
				aria-labelledby="perimetre-machines"
			>
				<div class="toolbar">
					<h3 id="perimetre-machines">
						{{ t('scope.hosts') }}
					</h3>
					<span class="spacer" />
					<template v-if="canManage">
						<button
							type="button"
							:class="{ quiet: adding !== null || editing !== null }"
							:aria-expanded="adding === 'host'"
							:disabled="busy"
							@click="adding === 'host' ? cancelAdding() : startAdding('host')"
						>
							<ActionIcon name="create" />{{ t('scope.addHost') }}
						</button>
						<button
							v-if="grouped.hosts.length > 0"
							type="button"
							class="quiet"
							:aria-expanded="adding === 'service'"
							:disabled="busy"
							@click="adding === 'service' ? cancelAdding() : startAdding('service')"
						>
							<ActionIcon name="create" />{{ t('scope.addService') }}
						</button>
					</template>
				</div>
				<form
					v-if="canManage && adding === 'host'"
					v-focus-first
					@submit.prevent="addHost"
				>
					<fieldset class="panel">
						<legend>{{ t('scope.addHost') }}</legend>
						<label for="perimetre-adresse">{{ t('scope.address') }}</label>
						<input
							id="perimetre-adresse"
							v-model="hostForm.address"
							required
							maxlength="64"
						>
						<label for="perimetre-nom-machine">{{ t('scope.hostname') }}</label>
						<input
							id="perimetre-nom-machine"
							v-model="hostForm.hostname"
							maxlength="255"
						>
						<label for="perimetre-systeme">{{ t('scope.operatingSystem') }}</label>
						<input
							id="perimetre-systeme"
							v-model="hostForm.operating_system"
							maxlength="255"
						>
						<label for="perimetre-machine-contraintes">{{ t('scope.constraints') }}</label>
						<textarea
							id="perimetre-machine-contraintes"
							v-model="hostForm.constraints"
							maxlength="2000"
						/>
						<label for="perimetre-machine-commentaire">{{ t('scope.comment') }}</label>
						<textarea
							id="perimetre-machine-commentaire"
							v-model="hostForm.comment"
							maxlength="2000"
						/>
						<label>
							<input
								v-model="hostForm.included"
								type="checkbox"
							> {{ t('scope.includedField') }}
						</label>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="create"
									:busy="busy"
								/>{{ t('scope.create') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelAdding"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>
				<form
					v-if="canManage && adding === 'service' && grouped.hosts.length > 0"
					v-focus-first
					@submit.prevent="addService"
				>
					<fieldset class="panel">
						<legend>{{ t('scope.addService') }}</legend>
						<label for="perimetre-service-machine">{{ t('scope.host') }}</label>
						<select
							id="perimetre-service-machine"
							v-model="serviceForm.parent_id"
							required
						>
							<option
								v-for="entry in grouped.hosts"
								:key="entry.host.id"
								:value="entry.host.id"
							>
								{{ entry.host.label }}
							</option>
						</select>
						<label for="perimetre-protocole">{{ t('scope.protocol') }}</label>
						<select
							id="perimetre-protocole"
							v-model="serviceForm.protocol"
						>
							<option
								v-for="protocol in SERVICE_PROTOCOLS"
								:key="protocol"
								:value="protocol"
							>
								{{ t(`scope.protocols.${protocol}`) }}
							</option>
						</select>
						<label for="perimetre-port">{{ t('scope.port') }}</label>
						<input
							id="perimetre-port"
							v-model="serviceForm.port"
							type="number"
							min="1"
							max="65535"
							required
						>
						<label for="perimetre-nom-service">{{ t('scope.serviceName') }}</label>
						<input
							id="perimetre-nom-service"
							v-model="serviceForm.name"
							maxlength="64"
						>
						<label for="perimetre-version">{{ t('scope.version') }}</label>
						<input
							id="perimetre-version"
							v-model="serviceForm.version"
							maxlength="255"
						>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="create"
									:busy="busy"
								/>{{ t('scope.create') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelAdding"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>
				<p v-if="grouped.hosts.length === 0">
					{{ t('scope.empty') }}
				</p>
				<table v-else>
					<caption class="visually-hidden">
						{{ t('scope.hostsCaption') }}
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{{ t('scope.host') }}
							</th>
							<th scope="col">
								{{ t('scope.addressColumn') }}
							</th>
							<th scope="col">
								{{ t('scope.services') }}
							</th>
							<th scope="col">
								{{ t('scope.inclusion') }}
							</th>
							<th scope="col">
								{{ t('scope.constraintsColumn') }}
							</th>
							<th
								v-if="canManage"
								scope="col"
							>
								{{ t('scope.actions') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="entry in grouped.hosts"
							:key="entry.host.id"
							:class="{ excluded: !entry.host.included }"
						>
							<th scope="row">
								{{ entry.host.label }}
							</th>
							<td>
								{{ entry.host.host?.address }}<template v-if="entry.host.host?.operating_system">
									<br><small>{{ entry.host.host.operating_system }}</small>
								</template>
							</td>
							<td>
								<span v-if="entry.services.length === 0">{{ t('scope.noService') }}</span>
								<ul
									v-else
									class="services"
								>
									<li
										v-for="service in entry.services"
										:key="service.id"
									>
										<span>
											{{ service.label }}<template v-if="service.service?.version">
												({{ service.service.version }})
											</template>
											<template v-if="!service.included">
												— {{ t('scope.excluded') }}
											</template>
										</span>
										<span
											v-if="canManage"
											class="item-actions"
										>
											<button
												type="button"
												:disabled="busy"
												:aria-label="t('scope.editObject', { label: service.label })"
												@click="edit(service)"
											>
												<ActionIcon name="edit" />
											</button>
											<button
												type="button"
												:disabled="busy"
												:aria-label="t('scope.deleteObject', { label: service.label })"
												@click="remove(service)"
											>
												<ActionIcon name="delete" />
											</button>
										</span>
									</li>
								</ul>
							</td>
							<td>
								<span
									class="tag"
									:class="entry.host.included ? 'tag-green' : 'tag-red'"
								>{{ entry.host.included ? t('scope.included') : t('scope.excluded') }}</span>
							</td>
							<td>
								{{ entry.host.constraints ?? (entry.host.comment === null ? '—' : '') }}
								<small
									v-if="entry.host.comment"
									class="host-comment"
								>{{ entry.host.comment }}</small>
							</td>
							<td
								v-if="canManage"
								class="row-actions"
							>
								<button
									type="button"
									:disabled="busy"
									@click="toggle(entry.host)"
								>
									<span aria-hidden="true">{{ entry.host.included ? t('scope.excludeShort') : t('scope.includeShort') }}</span>
									<span class="visually-hidden">{{ entry.host.included ? t('scope.exclude', { label: entry.host.label }) : t('scope.include', { label: entry.host.label }) }}</span>
								</button>
								<button
									type="button"
									:disabled="busy"
									@click="edit(entry.host)"
								>
									<ActionIcon name="edit" /><span class="visually-hidden">{{ t('scope.editObject', { label: entry.host.label }) }}</span>
								</button>
								<button
									type="button"
									:disabled="busy"
									@click="remove(entry.host)"
								>
									<ActionIcon name="delete" /><span class="visually-hidden">{{ t('scope.deleteObject', { label: entry.host.label }) }}</span>
								</button>
							</td>
						</tr>
					</tbody>
				</table>
			</section>

			<section
				class="scope-section"
				aria-labelledby="perimetre-comptes"
			>
				<div class="toolbar">
					<h3 id="perimetre-comptes">
						{{ t('scope.accounts') }}
					</h3>
					<span class="spacer" />
					<button
						v-if="canManage"
						type="button"
						class="quiet"
						:aria-expanded="adding === 'account'"
						:disabled="busy"
						@click="adding === 'account' ? cancelAdding() : startAdding('account')"
					>
						<ActionIcon name="create" />{{ t('scope.addAccount') }}
					</button>
				</div>
				<p>
					<small><NfIcon name="key" />{{ t('scope.noSecret') }}</small>
				</p>
				<form
					v-if="canManage && adding === 'account'"
					v-focus-first
					@submit.prevent="addAccount"
				>
					<fieldset class="panel">
						<legend>{{ t('scope.addAccount') }}</legend>
						<label for="perimetre-identifiant">{{ t('scope.username') }}</label>
						<input
							id="perimetre-identifiant"
							v-model="accountForm.username"
							required
							maxlength="255"
							autocomplete="off"
						>
						<label for="perimetre-role">{{ t('scope.roleDescription') }}</label>
						<input
							id="perimetre-role"
							v-model="accountForm.role_description"
							maxlength="255"
						>
						<label for="perimetre-compte-machine">{{ t('scope.accountParent') }}</label>
						<select
							id="perimetre-compte-machine"
							v-model="accountForm.parent_id"
						>
							<option value="">
								{{ t('scope.noParent') }}
							</option>
							<option
								v-for="parent in accountParents"
								:key="parent.id"
								:value="parent.id"
							>
								{{ t(parent.type === 'host' ? 'scope.parentHost' : 'scope.parentApplication', { label: parent.label }) }}
							</option>
						</select>
						<p
							v-if="error && errorInAccountForm"
							role="alert"
						>
							{{ error }}
						</p>
						<div class="form-actions">
							<button
								type="submit"
								:disabled="busy"
							>
								<ActionIcon
									name="create"
									:busy="busy"
								/>{{ t('scope.create') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="cancelAdding"
							>
								<ActionIcon name="cancel" />{{ t('common.cancel') }}
							</button>
						</div>
					</fieldset>
				</form>
				<p v-if="grouped.accounts.length === 0">
					{{ t('scope.empty') }}
				</p>
				<table v-else>
					<caption class="visually-hidden">
						{{ t('scope.accountsCaption') }}
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{{ t('scope.username') }}
							</th>
							<th scope="col">
								{{ t('scope.roleDescription') }}
							</th>
							<th scope="col">
								{{ t('scope.accountParent') }}
							</th>
							<th scope="col">
								{{ t('secrets.column') }}
							</th>
							<th scope="col">
								{{ t('scope.inclusion') }}
							</th>
							<th scope="col">
								{{ t('scope.comment') }}
							</th>
							<th
								v-if="canManage"
								scope="col"
							>
								{{ t('scope.actions') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="entry in grouped.accounts"
							:key="entry.account.id"
							:class="{ excluded: !entry.account.included }"
						>
							<th scope="row">
								{{ entry.account.label }}
							</th>
							<td>{{ entry.account.account?.role_description ?? '' }}</td>
							<td>{{ entry.parentLabel ?? t('scope.noParent') }}</td>
							<td>
								<span v-if="secretsUnavailable">{{ t('secrets.unavailable') }}</span>
								<AccountSecret
									v-else
									:test-id="id"
									:account="entry.account"
									:secret="secrets.get(entry.account.id) ?? null"
									:can-write="test.can_upload_documents"
									@saved="loadSecrets(id)"
								/>
							</td>
							<td>
								<span
									class="tag"
									:class="entry.account.included ? 'tag-green' : 'tag-red'"
								>{{ entry.account.included ? t('scope.included') : t('scope.excluded') }}</span>
							</td>
							<td>{{ entry.account.comment ?? '' }}</td>
							<td
								v-if="canManage"
								class="row-actions"
							>
								<button
									type="button"
									:disabled="busy"
									@click="edit(entry.account)"
								>
									<ActionIcon name="edit" /><span class="visually-hidden">{{ t('scope.editObject', { label: entry.account.label }) }}</span>
								</button>
								<button
									type="button"
									:disabled="busy"
									@click="remove(entry.account)"
								>
									<ActionIcon name="delete" /><span class="visually-hidden">{{ t('scope.deleteObject', { label: entry.account.label }) }}</span>
								</button>
							</td>
						</tr>
					</tbody>
				</table>
			</section>
		</div>
	</template>
</template>

<style scoped>
/* Machines, puis comptes : titre et boutons d'ajout sur une ligne, au-dessus de leur formulaire et de leur tableau. */
.scope-section {
	display: flex;
	flex-direction: column;
	gap: 0.6lh;
	min-width: 0;
}

/* Formulaire d'ajout : toute la largeur ; la marge laisse sa place au titre posé dans le trait. */
.scope-section > form > .panel {
	align-self: stretch;
	margin-block-start: 0.5lh;
}

/* Un service par ligne : texte à gauche, boutons alignés à droite d'une ligne à l'autre. */
.services li {
	display: flex;
	align-items: center;
	justify-content: space-between;
}

/* Le tiret de liste de WebTUI deviendrait un élément de la ligne. */
.services li::before {
	content: none;
}

.host-comment {
	display: block;
}
</style>
