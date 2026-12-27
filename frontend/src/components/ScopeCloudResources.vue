<!--
	Ressources cloud et SaaS du périmètre (engagement-7, 11.07) : fournisseur,
	type, identifiant, régions, services inclus et exclus, accès fourni,
	autorisation du fournisseur ou de l'éditeur (référence et date) et contraintes
	de coût. Une ressource incluse sans autorisation complète est signalée ; la
	fiche du test le rappelle au passage « En cours ».

	Les écritures passent par la fonction `write` de l'écran Périmètre, qui
	recharge le périmètre et annonce le résultat.
-->
<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { deleteJson, patchJson, postJson } from '../api/client'
import {
	CLOUD_PROVIDERS,
	CLOUD_RESOURCE_KINDS,
	type CloudProvider,
	type CloudResourceKind,
	type ScopeObject,
} from '../api/scope'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Ressources cloud du périmètre, triées par libellé. */
	resources: ScopeObject[]
	/** Vrai si l'utilisateur tient le périmètre. */
	canManage: boolean
	/** Écriture en cours sur l'écran. */
	busy: boolean
	/** Exécute une écriture, recharge le périmètre et annonce le résultat. */
	write: (request: () => Promise<unknown>, done: string) => Promise<boolean>
}>()

const { t } = useI18n()

/** Saisie du formulaire d'ajout ou de modification. */
interface CloudForm {
	label: string
	provider: CloudProvider
	kind: CloudResourceKind
	identifier: string
	regions: string
	services_included: string
	services_excluded: string
	access: string
	authorization_reference: string
	authorization_date: string
	cost_constraints: string
	included: boolean
	comment: string
	constraints: string
}

/**
 * Formulaire vide, ou prérempli avec une ressource.
 *
 * @param resource Ressource modifiée, ou null pour un ajout.
 * @returns La saisie.
 */
function formOf(resource: ScopeObject | null): CloudForm {
	const detail = resource?.cloud_resource

	return {
		// Libellé déduit (identifiant) : laissé vide pour qu'il suive l'identifiant.
		label: resource !== null && resource.label !== detail?.identifier ? resource.label : '',
		provider: detail?.provider ?? 'aws',
		kind: detail?.kind ?? 'account',
		identifier: detail?.identifier ?? '',
		regions: detail?.regions ?? '',
		services_included: detail?.services_included ?? '',
		services_excluded: detail?.services_excluded ?? '',
		access: detail?.access ?? '',
		authorization_reference: detail?.authorization_reference ?? '',
		authorization_date: detail?.authorization_date ?? '',
		cost_constraints: detail?.cost_constraints ?? '',
		included: resource?.included ?? true,
		comment: resource?.comment ?? '',
		constraints: resource?.constraints ?? '',
	}
}

/** Formulaire ouvert : ajout (null) ou modification d'une ressource. */
const open = ref(false)
const editing = ref<ScopeObject | null>(null)
const form = ref<CloudForm>(formOf(null))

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
 * @param resource Ressource à modifier, ou null pour un ajout.
 */
function start(resource: ScopeObject | null): void {
	editing.value = resource
	form.value = formOf(resource)
	open.value = true
}

/** Ferme le formulaire sans rien enregistrer. */
function close(): void {
	open.value = false
	editing.value = null
}

/** Ajoute ou modifie la ressource, puis ferme le formulaire. */
async function submit(): Promise<void> {
	const current = form.value
	const body = {
		label: optional(current.label),
		provider: current.provider,
		kind: current.kind,
		identifier: current.identifier.trim(),
		regions: optional(current.regions),
		services_included: optional(current.services_included),
		services_excluded: optional(current.services_excluded),
		access: optional(current.access),
		authorization_reference: optional(current.authorization_reference),
		authorization_date: optional(current.authorization_date),
		cost_constraints: optional(current.cost_constraints),
		included: current.included,
		comment: optional(current.comment),
		constraints: optional(current.constraints),
	}
	const target = editing.value
	const done = target === null
		? await props.write(() => postJson(`/tests/${encodeURIComponent(props.testId)}/scope-objects`, { type: 'cloud_resource', ...body }), t('scope.created'))
		: await props.write(() => patchJson(`/scope-objects/${encodeURIComponent(target.id)}`, body), t('common.saved'))
	if (done) {
		close()
	}
}

/**
 * Inclut ou exclut une ressource.
 *
 * @param resource Ressource visée.
 */
async function toggle(resource: ScopeObject): Promise<void> {
	await props.write(() => patchJson(`/scope-objects/${encodeURIComponent(resource.id)}`, { included: !resource.included }), t('common.saved'))
}

/**
 * Supprime une ressource après confirmation ; ses applications restent.
 *
 * @param resource Ressource à supprimer.
 */
async function remove(resource: ScopeObject): Promise<void> {
	if (globalThis.confirm(t('cloud.confirmDelete', { label: resource.label }))) {
		await props.write(() => deleteJson(`/scope-objects/${encodeURIComponent(resource.id)}`), t('scope.deleted'))
	}
}

/**
 * Vrai si l'autorisation du fournisseur est tracée (référence et date).
 *
 * @param resource Ressource cloud.
 * @returns Vrai si elle est complète.
 */
function authorized(resource: ScopeObject): boolean {
	const detail = resource.cloud_resource

	return (detail?.authorization_reference ?? '').trim() !== '' && (detail?.authorization_date ?? '') !== ''
}

/**
 * Date AAAA-MM-JJ affichée en JJ/MM/AAAA, sans conversion de fuseau.
 *
 * @param date Date de l'API.
 * @returns La date lisible.
 */
function day(date: string): string {
	const [year, month, dayOfMonth] = date.split('-')

	return `${dayOfMonth}/${month}/${year}`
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
			<ActionIcon name="create" />{{ t('cloud.add') }}
		</button>
	</div>

	<form
		v-if="open"
		:key="editing?.id ?? 'ajout'"
		v-focus-first
		@submit.prevent="submit"
	>
		<fieldset class="panel">
			<legend>{{ editing === null ? t('cloud.add') : t('scope.editing', { label: editing.label }) }}</legend>
			<label for="cloud-fournisseur">{{ t('cloud.provider') }}</label>
			<select
				id="cloud-fournisseur"
				v-model="form.provider"
			>
				<option
					v-for="provider in CLOUD_PROVIDERS"
					:key="provider"
					:value="provider"
				>
					{{ t(`cloud.providers.${provider}`) }}
				</option>
			</select>
			<label for="cloud-type">{{ t('cloud.kind') }}</label>
			<select
				id="cloud-type"
				v-model="form.kind"
			>
				<option
					v-for="kind in CLOUD_RESOURCE_KINDS"
					:key="kind"
					:value="kind"
				>
					{{ t(`cloud.kinds.${kind}`) }}
				</option>
			</select>
			<label for="cloud-identifiant">{{ t('cloud.identifier') }}</label>
			<input
				id="cloud-identifiant"
				v-model="form.identifier"
				required
				maxlength="255"
			>
			<label for="cloud-libelle">{{ t('scope.label') }}</label>
			<input
				id="cloud-libelle"
				v-model="form.label"
				maxlength="255"
				:placeholder="form.identifier"
			>
			<label for="cloud-regions">{{ t('cloud.regions') }}</label>
			<input
				id="cloud-regions"
				v-model="form.regions"
				maxlength="2000"
			>
			<label for="cloud-services-inclus">{{ t('cloud.servicesIncluded') }}</label>
			<textarea
				id="cloud-services-inclus"
				v-model="form.services_included"
				maxlength="2000"
			/>
			<label for="cloud-services-exclus">{{ t('cloud.servicesExcluded') }}</label>
			<textarea
				id="cloud-services-exclus"
				v-model="form.services_excluded"
				maxlength="2000"
			/>
			<label for="cloud-acces">{{ t('cloud.access') }}</label>
			<input
				id="cloud-acces"
				v-model="form.access"
				maxlength="2000"
				aria-describedby="cloud-acces-aide"
			>
			<small id="cloud-acces-aide">{{ t('cloud.accessHelp') }}</small>
			<label for="cloud-autorisation-reference">{{ t('cloud.authorizationReference') }}</label>
			<input
				id="cloud-autorisation-reference"
				v-model="form.authorization_reference"
				maxlength="255"
			>
			<label for="cloud-autorisation-date">{{ t('cloud.authorizationDate') }}</label>
			<input
				id="cloud-autorisation-date"
				v-model="form.authorization_date"
				type="date"
			>
			<label for="cloud-cout">{{ t('cloud.costConstraints') }}</label>
			<textarea
				id="cloud-cout"
				v-model="form.cost_constraints"
				maxlength="2000"
			/>
			<label>
				<input
					v-model="form.included"
					type="checkbox"
				> {{ t('scope.includedField') }}
			</label>
			<label for="cloud-commentaire">{{ t('scope.comment') }}</label>
			<textarea
				id="cloud-commentaire"
				v-model="form.comment"
				maxlength="2000"
			/>
			<label for="cloud-contraintes">{{ t('scope.constraints') }}</label>
			<textarea
				id="cloud-contraintes"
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

	<p v-if="resources.length === 0">
		{{ t('scope.empty') }}
	</p>
	<table v-else>
		<caption class="visually-hidden">
			{{ t('cloud.caption') }}
		</caption>
		<thead>
			<tr>
				<th scope="col">
					{{ t('cloud.resource') }}
				</th>
				<th scope="col">
					{{ t('cloud.providerAndKind') }}
				</th>
				<th scope="col">
					{{ t('cloud.regions') }}
				</th>
				<th scope="col">
					{{ t('cloud.services') }}
				</th>
				<th scope="col">
					{{ t('cloud.authorization') }}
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
				v-for="resource in resources"
				:key="resource.id"
				:class="{ excluded: !resource.included }"
			>
				<th scope="row">
					{{ resource.label }}<template v-if="resource.label !== resource.cloud_resource?.identifier">
						<br><small>{{ resource.cloud_resource?.identifier }}</small>
					</template>
					<template v-if="resource.cloud_resource?.access">
						<br><small>{{ t('cloud.accessShort', { access: resource.cloud_resource.access }) }}</small>
					</template>
				</th>
				<td>
					{{ resource.cloud_resource ? t(`cloud.providers.${resource.cloud_resource.provider}`) : '' }}<br>
					<small>{{ resource.cloud_resource ? t(`cloud.kinds.${resource.cloud_resource.kind}`) : '' }}</small>
				</td>
				<td>{{ resource.cloud_resource?.regions ?? '' }}</td>
				<td>
					<template v-if="resource.cloud_resource?.services_included">
						{{ t('cloud.includedList', { services: resource.cloud_resource.services_included }) }}
					</template>
					<template v-if="resource.cloud_resource?.services_excluded">
						<br>{{ t('cloud.excludedList', { services: resource.cloud_resource.services_excluded }) }}
					</template>
					<template v-if="resource.cloud_resource?.cost_constraints">
						<br><small>{{ t('cloud.costShort', { constraints: resource.cloud_resource.cost_constraints }) }}</small>
					</template>
				</td>
				<td>
					<span
						v-if="authorized(resource)"
						class="tag tag-green"
					>{{ t('cloud.authorizedOn', { reference: resource.cloud_resource?.authorization_reference ?? '', date: day(resource.cloud_resource?.authorization_date ?? '') }) }}</span>
					<span
						v-else
						class="tag tag-yellow"
					>{{ t('cloud.authorizationMissing') }}</span>
				</td>
				<td>
					<span
						class="tag"
						:class="resource.included ? 'tag-green' : 'tag-red'"
					>{{ resource.included ? t('scope.included') : t('scope.excluded') }}</span>
				</td>
				<td
					v-if="canManage"
					class="row-actions"
				>
					<button
						type="button"
						:disabled="busy"
						@click="toggle(resource)"
					>
						<span aria-hidden="true">{{ resource.included ? t('scope.excludeShort') : t('scope.includeShort') }}</span>
						<span class="visually-hidden">{{ resource.included ? t('scope.exclude', { label: resource.label }) : t('scope.include', { label: resource.label }) }}</span>
					</button>
					<button
						type="button"
						:disabled="busy"
						@click="start(resource)"
					>
						<ActionIcon name="edit" /><span class="visually-hidden">{{ t('scope.editObject', { label: resource.label }) }}</span>
					</button>
					<button
						type="button"
						:disabled="busy"
						@click="remove(resource)"
					>
						<ActionIcon name="delete" /><span class="visually-hidden">{{ t('scope.deleteObject', { label: resource.label }) }}</span>
					</button>
				</td>
			</tr>
		</tbody>
	</table>
</template>
