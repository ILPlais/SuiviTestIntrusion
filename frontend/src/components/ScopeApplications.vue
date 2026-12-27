<!--
	Applications du périmètre (engagement-7, 11.07) : applications web, API et
	mobiles avec leur URL ou identifiant de paquet, version, environnement,
	plateformes, documentation fournie et fonctions exclues. Chacune peut être
	rattachée à son hébergement (machine ou ressource cloud) ; ses comptes de
	test, déclarés dans l'onglet Réseau, sont rappelés ici.

	Les écritures passent par la fonction `write` de l'écran Périmètre, qui
	recharge le périmètre et annonce le résultat.
-->
<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { deleteJson, patchJson, postJson } from '../api/client'
import {
	APPLICATION_DOCUMENTATION,
	APPLICATION_ENVIRONMENTS,
	APPLICATION_KINDS,
	type ApplicationDocumentation,
	type ApplicationEntry,
	type ApplicationEnvironment,
	type ApplicationKind,
	type ScopeObject,
} from '../api/scope'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Applications du périmètre, avec leur hébergement et leurs comptes. */
	entries: ApplicationEntry[]
	/** Hébergements possibles : machines et ressources cloud du périmètre. */
	hostings: ScopeObject[]
	/** Vrai si l'utilisateur tient le périmètre. */
	canManage: boolean
	/** Écriture en cours sur l'écran. */
	busy: boolean
	/** Exécute une écriture, recharge le périmètre et annonce le résultat. */
	write: (request: () => Promise<unknown>, done: string) => Promise<boolean>
}>()

const { t } = useI18n()

/** Saisie du formulaire d'ajout ou de modification. */
interface ApplicationForm {
	label: string
	kind: ApplicationKind
	locator: string
	version: string
	environment: ApplicationEnvironment | ''
	platforms: string
	documentation: ApplicationDocumentation[]
	excluded_functions: string
	parent_id: string
	included: boolean
	comment: string
	constraints: string
}

/**
 * Formulaire vide, ou prérempli avec une application.
 *
 * @param application Application modifiée, ou null pour un ajout.
 * @returns La saisie.
 */
function formOf(application: ScopeObject | null): ApplicationForm {
	const detail = application?.application

	return {
		// Libellé déduit (URL ou paquet) : laissé vide pour qu'il suive l'URL.
		label: application !== null && application.label !== detail?.locator ? application.label : '',
		kind: detail?.kind ?? 'web',
		locator: detail?.locator ?? '',
		version: detail?.version ?? '',
		environment: detail?.environment ?? '',
		platforms: detail?.platforms ?? '',
		documentation: [...(detail?.documentation ?? [])],
		excluded_functions: detail?.excluded_functions ?? '',
		parent_id: application?.parent_id ?? '',
		included: application?.included ?? true,
		comment: application?.comment ?? '',
		constraints: application?.constraints ?? '',
	}
}

const open = ref(false)
/** Application modifiée, ou null pour un ajout. */
const editing = ref<ScopeObject | null>(null)
const form = ref<ApplicationForm>(formOf(null))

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
 * Ouvre le formulaire, vide ou prérempli.
 *
 * @param application Application à modifier, ou null pour un ajout.
 */
function start(application: ScopeObject | null): void {
	editing.value = application
	form.value = formOf(application)
	open.value = true
}

/** Ferme le formulaire sans rien enregistrer. */
function close(): void {
	open.value = false
	editing.value = null
}

/** Ajoute ou modifie l'application, puis ferme le formulaire. */
async function submit(): Promise<void> {
	const current = form.value
	const body = {
		label: optional(current.label),
		kind: current.kind,
		locator: current.locator.trim(),
		version: optional(current.version),
		environment: current.environment === '' ? null : current.environment,
		platforms: optional(current.platforms),
		// Ordre fixe de la liste, quel que soit l'ordre des cases cochées.
		documentation: APPLICATION_DOCUMENTATION.filter((item) => current.documentation.includes(item)),
		excluded_functions: optional(current.excluded_functions),
		parent_id: current.parent_id === '' ? null : current.parent_id,
		included: current.included,
		comment: optional(current.comment),
		constraints: optional(current.constraints),
	}
	const target = editing.value
	const done = target === null
		? await props.write(() => postJson(`/tests/${encodeURIComponent(props.testId)}/scope-objects`, { type: 'application', ...body }), t('scope.created'))
		: await props.write(() => patchJson(`/scope-objects/${encodeURIComponent(target.id)}`, body), t('common.saved'))
	if (done) {
		close()
	}
}

/**
 * Inclut ou exclut une application.
 *
 * @param application Application visée.
 */
async function toggle(application: ScopeObject): Promise<void> {
	await props.write(() => patchJson(`/scope-objects/${encodeURIComponent(application.id)}`, { included: !application.included }), t('common.saved'))
}

/**
 * Supprime une application après confirmation ; ses comptes restent, détachés.
 *
 * @param application Application à supprimer.
 */
async function remove(application: ScopeObject): Promise<void> {
	if (globalThis.confirm(t('applications.confirmDelete', { label: application.label }))) {
		await props.write(() => deleteJson(`/scope-objects/${encodeURIComponent(application.id)}`), t('scope.deleted'))
	}
}

/**
 * Libellé d'un hébergement dans la liste : machine ou ressource cloud.
 *
 * @param hosting Machine ou ressource cloud.
 * @returns Le libellé avec la nature de l'hébergement.
 */
function hostingOption(hosting: ScopeObject): string {
	return t(hosting.type === 'host' ? 'applications.hostingHost' : 'applications.hostingCloud', { label: hosting.label })
}
</script>

<template>
	<div
		v-if="canManage"
		class="toolbar"
	>
		<button
			type="button"
			:class="{ quiet: open }"
			:aria-expanded="open && editing === null"
			@click="open && editing === null ? close() : start(null)"
		>
			<ActionIcon name="create" />{{ t('applications.add') }}
		</button>
	</div>

	<form
		v-if="open"
		:key="editing?.id ?? 'ajout'"
		v-focus-first
		@submit.prevent="submit"
	>
		<fieldset class="panel">
			<legend>{{ editing === null ? t('applications.add') : t('scope.editing', { label: editing.label }) }}</legend>
			<label for="application-type">{{ t('applications.kind') }}</label>
			<select
				id="application-type"
				v-model="form.kind"
			>
				<option
					v-for="kind in APPLICATION_KINDS"
					:key="kind"
					:value="kind"
				>
					{{ t(`applications.kinds.${kind}`) }}
				</option>
			</select>
			<label for="application-adresse">{{ form.kind === 'mobile' ? t('applications.package') : t('applications.url') }}</label>
			<input
				id="application-adresse"
				v-model="form.locator"
				required
				maxlength="2048"
			>
			<label for="application-libelle">{{ t('scope.label') }}</label>
			<input
				id="application-libelle"
				v-model="form.label"
				maxlength="255"
				:placeholder="form.locator"
			>
			<label for="application-version">{{ t('scope.version') }}</label>
			<input
				id="application-version"
				v-model="form.version"
				maxlength="255"
			>
			<label for="application-environnement">{{ t('applications.environment') }}</label>
			<select
				id="application-environnement"
				v-model="form.environment"
			>
				<option value="">
					{{ t('common.none') }}
				</option>
				<option
					v-for="environment in APPLICATION_ENVIRONMENTS"
					:key="environment"
					:value="environment"
				>
					{{ t(`applications.environments.${environment}`) }}
				</option>
			</select>
			<label for="application-plateformes">{{ t('applications.platforms') }}</label>
			<input
				id="application-plateformes"
				v-model="form.platforms"
				maxlength="255"
				aria-describedby="application-plateformes-aide"
			>
			<small id="application-plateformes-aide">{{ t('applications.platformsHelp') }}</small>
			<fieldset class="checks">
				<legend>{{ t('applications.documentation') }}</legend>
				<label
					v-for="item in APPLICATION_DOCUMENTATION"
					:key="item"
				>
					<input
						v-model="form.documentation"
						type="checkbox"
						:value="item"
					> {{ t(`applications.documentations.${item}`) }}
				</label>
			</fieldset>
			<label for="application-fonctions-exclues">{{ t('applications.excludedFunctions') }}</label>
			<textarea
				id="application-fonctions-exclues"
				v-model="form.excluded_functions"
				maxlength="2000"
			/>
			<label for="application-hebergement">{{ t('applications.hosting') }}</label>
			<select
				id="application-hebergement"
				v-model="form.parent_id"
			>
				<option value="">
					{{ t('applications.noHosting') }}
				</option>
				<option
					v-for="hosting in hostings"
					:key="hosting.id"
					:value="hosting.id"
				>
					{{ hostingOption(hosting) }}
				</option>
			</select>
			<label>
				<input
					v-model="form.included"
					type="checkbox"
				> {{ t('scope.includedField') }}
			</label>
			<label for="application-commentaire">{{ t('scope.comment') }}</label>
			<textarea
				id="application-commentaire"
				v-model="form.comment"
				maxlength="2000"
			/>
			<label for="application-contraintes">{{ t('scope.constraints') }}</label>
			<textarea
				id="application-contraintes"
				v-model="form.constraints"
				maxlength="2000"
			/>
			<div class="form-actions">
				<button
					type="submit"
					:disabled="busy"
				>
					<ActionIcon
						:name="editing === null ? 'create' : 'save'"
						:busy="busy"
					/>{{ editing === null ? t('scope.create') : t('common.save') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="close"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</fieldset>
	</form>

	<p v-if="entries.length === 0">
		{{ t('scope.empty') }}
	</p>
	<table v-else>
		<caption class="visually-hidden">
			{{ t('applications.caption') }}
		</caption>
		<thead>
			<tr>
				<th scope="col">
					{{ t('applications.application') }}
				</th>
				<th scope="col">
					{{ t('applications.kindAndEnvironment') }}
				</th>
				<th scope="col">
					{{ t('applications.documentation') }}
				</th>
				<th scope="col">
					{{ t('applications.excludedFunctions') }}
				</th>
				<th scope="col">
					{{ t('applications.hosting') }}
				</th>
				<th scope="col">
					{{ t('scope.accounts') }}
				</th>
				<th scope="col">
					{{ t('scope.inclusion') }}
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
				v-for="entry in entries"
				:key="entry.application.id"
				:class="{ excluded: !entry.application.included }"
			>
				<th scope="row">
					{{ entry.application.label }}<template v-if="entry.application.label !== entry.application.application?.locator">
						<br><small>{{ entry.application.application?.locator }}</small>
					</template>
					<template v-if="entry.application.application?.version">
						<br><small>{{ t('applications.versionShort', { version: entry.application.application.version }) }}</small>
					</template>
				</th>
				<td>
					{{ entry.application.application ? t(`applications.kinds.${entry.application.application.kind}`) : '' }}<template v-if="entry.application.application?.environment">
						<br><small>{{ t(`applications.environments.${entry.application.application.environment}`) }}</small>
					</template>
					<template v-if="entry.application.application?.platforms">
						<br><small>{{ entry.application.application.platforms }}</small>
					</template>
				</td>
				<td>
					{{ (entry.application.application?.documentation ?? []).map((item) => t(`applications.documentations.${item}`)).join(', ') }}
				</td>
				<td>{{ entry.application.application?.excluded_functions ?? '' }}</td>
				<td>{{ entry.hostingLabel ?? t('applications.noHosting') }}</td>
				<td>
					<span v-if="entry.accounts.length === 0">{{ t('applications.noAccount') }}</span>
					<ul v-else>
						<li
							v-for="account in entry.accounts"
							:key="account.id"
						>
							{{ account.label }}<template v-if="account.account?.role_description">
								({{ account.account.role_description }})
							</template>
						</li>
					</ul>
				</td>
				<td>
					<span
						class="tag"
						:class="entry.application.included ? 'tag-green' : 'tag-red'"
					>{{ entry.application.included ? t('scope.included') : t('scope.excluded') }}</span>
				</td>
				<td
					v-if="canManage"
					class="row-actions"
				>
					<button
						type="button"
						:disabled="busy"
						@click="toggle(entry.application)"
					>
						<span aria-hidden="true">{{ entry.application.included ? t('scope.excludeShort') : t('scope.includeShort') }}</span>
						<span class="visually-hidden">{{ entry.application.included ? t('scope.exclude', { label: entry.application.label }) : t('scope.include', { label: entry.application.label }) }}</span>
					</button>
					<button
						type="button"
						:disabled="busy"
						@click="start(entry.application)"
					>
						<ActionIcon name="edit" /><span class="visually-hidden">{{ t('scope.editObject', { label: entry.application.label }) }}</span>
					</button>
					<button
						type="button"
						:disabled="busy"
						@click="remove(entry.application)"
					>
						<ActionIcon name="delete" /><span class="visually-hidden">{{ t('scope.deleteObject', { label: entry.application.label }) }}</span>
					</button>
				</td>
			</tr>
		</tbody>
	</table>
</template>
