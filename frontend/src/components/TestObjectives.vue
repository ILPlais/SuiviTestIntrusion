<!--
	Objectifs d'un test (engagement-6, 11.08, maquette 05 de 15.01) : liste
	numérotée O-1, O-2…, déclaration, modification et suppression par
	l'équipe du test ; lecture pour les autres membres de l'organisation. Le
	formulaire, commun à la déclaration et à la modification, s'ouvre à la
	demande au-dessus de la liste.
	Un numéro supprimé n'est jamais réattribué : les tâches et le rapport
	peuvent le citer.
-->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { createObjective, deleteObjective, fetchObjectives, updateObjective, type Objective } from '../api/objectives'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Vrai si l'utilisateur peut modifier les objectifs (équipe du test). */
	canManage: boolean
}>()

const emit = defineEmits<{
	/** Nombre d'objectifs, après chaque chargement. */
	count: [count: number]
}>()

const { t } = useI18n()

const objectives = ref<Objective[]>([])
const loading = ref(true)
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/** Vrai pendant une saisie : déclaration ou modification. */
const open = ref(false)
/** Objectif en cours de modification ; null pour une déclaration. */
const editing = ref<Objective | null>(null)
const form = ref({ title: '', description: '' })

/**
 * Charge les objectifs du test.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	try {
		const received = await fetchObjectives(testId)
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			objectives.value = received
			emit('count', received.length)
		}
	} catch {
		error.value = t('auth.unexpected')
	} finally {
		loading.value = false
	}
}

/**
 * Exécute une écriture, annonce son résultat puis recharge la liste.
 *
 * @param change Appel à l'API.
 * @param done Message annoncé en cas de succès.
 * @returns Vrai si l'écriture a réussi.
 */
async function write(change: () => Promise<unknown>, done: string): Promise<boolean> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		await change()
		message.value = done
		await load(props.testId)

		return true
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')

		return false
	} finally {
		busy.value = false
	}
}

/** Referme le formulaire. */
function close(): void {
	open.value = false
	editing.value = null
}

/** Abandonne la saisie, avec l'erreur qu'elle a pu provoquer. */
function cancel(): void {
	close()
	error.value = null
}

/**
 * Ouvre le formulaire, vide ou prérempli.
 *
 * @param objective Objectif à modifier, ou null pour une déclaration.
 */
function start(objective: Objective | null): void {
	editing.value = objective
	form.value = { title: objective?.title ?? '', description: objective?.description ?? '' }
	open.value = true
}

/** Déclare un objectif, ou enregistre celui en cours de modification ; le formulaire se referme. */
async function submit(): Promise<void> {
	const fields = { title: form.value.title.trim(), description: form.value.description.trim() || null }
	const current = editing.value
	const done = current
		? await write(() => updateObjective(current.id, fields), t('common.saved'))
		: await write(() => createObjective(props.testId, fields), t('objectives.created'))
	if (done) {
		close()
	}
}

/**
 * Supprime un objectif, après confirmation.
 *
 * @param objective Objectif à supprimer.
 */
async function remove(objective: Objective): Promise<void> {
	if (!globalThis.confirm(t('objectives.confirmDelete', { reference: objective.reference, title: objective.title }))) {
		return
	}

	if (await write(() => deleteObjective(objective.id), t('objectives.deleted')) && editing.value?.id === objective.id) {
		close()
	}
}

watch(() => props.testId, (testId) => {
	loading.value = true
	message.value = null
	cancel()
	void load(testId)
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
			<p class="intro">
				{{ t('objectives.intro') }}
			</p>
			<button
				v-if="canManage"
				type="button"
				:class="{ quiet: open }"
				:aria-expanded="open && editing === null"
				@click="open && editing === null ? cancel() : start(null)"
			>
				<ActionIcon name="create" />{{ t('objectives.add') }}
			</button>
		</div>
		<form
			v-if="canManage && open"
			:key="editing?.id ?? 'declaration'"
			v-focus-first
			@submit.prevent="submit"
		>
			<fieldset class="panel">
				<legend>
					{{ editing ? t('objectives.editing', { reference: editing.reference }) : t('objectives.add') }}
				</legend>
				<label for="objectif-titre">{{ t('objectives.title') }}</label>
				<input
					id="objectif-titre"
					v-model="form.title"
					required
					maxlength="255"
				>
				<label for="objectif-description">{{ t('objectives.description') }}</label>
				<textarea
					id="objectif-description"
					v-model="form.description"
					rows="3"
					maxlength="5000"
				/>
				<div class="form-actions">
					<button
						type="submit"
						:disabled="busy"
					>
						<ActionIcon
							:name="editing ? 'save' : 'create'"
							:busy="busy"
						/>{{ editing ? t('common.save') : t('objectives.create') }}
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
		<p v-if="objectives.length === 0">
			{{ t('objectives.empty') }}
		</p>
		<table v-else>
			<caption class="visually-hidden">
				{{ t('objectives.caption') }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('objectives.reference') }}
					</th>
					<th scope="col">
						{{ t('objectives.objective') }}
					</th>
					<th
						v-if="canManage"
						scope="col"
					>
						<span class="visually-hidden">{{ t('objectives.actions') }}</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="objective in objectives"
					:key="objective.id"
				>
					<th scope="row">
						{{ objective.reference }}
					</th>
					<td>
						<strong>{{ objective.title }}</strong>
						<p
							v-if="objective.description"
							class="objective-description"
						>
							{{ objective.description }}
						</p>
					</td>
					<td
						v-if="canManage"
						class="row-actions"
					>
						<button
							type="button"
							:aria-label="t('objectives.editNamed', { reference: objective.reference })"
							@click="start(objective)"
						>
							<ActionIcon name="edit" />{{ t('common.edit') }}
						</button>
						<button
							type="button"
							:disabled="busy"
							:aria-label="t('objectives.deleteNamed', { reference: objective.reference })"
							@click="remove(objective)"
						>
							<ActionIcon name="delete" />{{ t('objectives.delete') }}
						</button>
					</td>
				</tr>
			</tbody>
		</table>
	</template>
</template>

<style scoped>
/* L'introduction occupe la place libre et passe à la ligne, le bouton reste à sa droite. */
.intro {
	flex: 1 1 40ch;
}
</style>
