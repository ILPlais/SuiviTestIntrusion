<!--
	Synthèse d'un test (socle-9, maquette 02 de 15.01) : risque global, fiche du
	test à côté des vulnérabilités par phase, équipe (engagement-9), commentaires,
	puis les deux historiques, repliés ; dans le gabarit TestLayout, qui porte le
	titre, le bandeau et le menu.

	Fiche d'un test d'intrusion (engagement-2, 11.05, 11.08) : lecture pour tous
	les membres de l'organisation, avec les phases et l'historique des statuts ;
	modification et changement de statut par un chef de projet de l'organisation
	ou un administrateur ; suppression par un administrateur. Les deux formulaires
	s'ouvrent à la demande, un seul à la fois, dans le cadre de la fiche.

	Alerte au passage « En cours » (engagement-7) : ressources cloud incluses
	dont l'autorisation du fournisseur (référence et date) n'est pas tracée.
-->
<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ApiError, deleteJson, getJson, patchJson, postJson } from '../api/client'
import { TEST_EXPOSURES, TEST_STATUSES, TEST_TYPES, type PenetrationTest, type StatusChange, type TestExposure, type TestStatus, type TestType } from '../api/penetrationTests'
import { useAuthStore } from '../stores/auth'
import { formatDateTime, fromLocalInput, toLocalInput } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'
import { TEST_CONTEXT } from '../api/testContext'
import ActionIcon from '../components/ActionIcon.vue'
import RiskSummary from '../components/RiskSummary.vue'
import ChangeHistory from '../components/ChangeHistory.vue'
import TeamComments from '../components/TeamComments.vue'
import TestTeam from '../components/TestTeam.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t, locale } = useI18n()
const auth = useAuthStore()
const router = useRouter()
/** Contexte du gabarit : recharger le bandeau après une écriture. */
const context = inject(TEST_CONTEXT, null)

const test = ref<PenetrationTest | null>(null)
/** Augmente à chaque fiche reçue : l'historique des modifications est alors relu. */
const historyRevision = ref(0)
watch(test, () => {
	historyRevision.value++
})
const missing = ref(false)
/** Formulaire ouvert dans le cadre de la fiche, un seul à la fois. */
const action = ref<'none' | 'edit' | 'status'>('none')
/** Historique des statuts : replié tant qu'on ne le demande pas, comme ChangeHistory. */
const historyOpen = ref(false)
const form = ref({
	reference: '',
	title: '',
	type: 'grey_box' as TestType,
	exposure: 'internal' as TestExposure,
	planned_start: '',
	planned_end: '',
})
const transition = ref({ status: '' as TestStatus | '', comment: '' })
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/** Statuts vers lesquels le test peut passer : tous sauf le statut courant. */
const targets = computed(() => TEST_STATUSES.filter((status) => status !== test.value?.status))

/**
 * Date de l'API affichée dans la langue courante.
 *
 * @param iso Date ISO 8601 en UTC, ou null.
 * @returns La date formatée, ou « non renseigné ».
 */
function display(iso: string | null): string {
	return (iso === null ? null : formatDateTime(iso, locale.value)) ?? t('common.none')
}

/**
 * Ligne de l'historique : date, transition (ou création), auteur et commentaire.
 *
 * @param change Entrée de l'historique des statuts.
 * @returns La phrase à afficher, entièrement traduite.
 */
function historyLine(change: StatusChange): string {
	const to = t(`tests.statuses.${change.to}`)
	const line = t('tests.historyEntry', {
		date: display(change.changed_at),
		change: change.from ? t('tests.historyChange', { from: t(`tests.statuses.${change.from}`), to }) : t('tests.historyCreated', { to }),
		author: change.author ?? t('tests.unknownAuthor'),
	})
	return change.comment ? t('tests.historyComment', { line, comment: change.comment }) : line
}

/**
 * Ouvre un formulaire dans le cadre de la fiche ; les messages de l'action
 * précédente ne le concernent pas.
 *
 * @param kind Modification de la fiche ou changement de statut.
 */
function openForm(kind: 'edit' | 'status'): void {
	action.value = kind
	message.value = null
	error.value = null
}

/** Referme le formulaire ouvert et oublie sa saisie (edit() repart de la fiche enregistrée). */
function closeForm(): void {
	action.value = 'none'
	transition.value = { status: '', comment: '' }
	error.value = null
}

/**
 * Charge la fiche ; un test étranger ou inconnu donne « introuvable ».
 *
 * @param id Identifiant du test.
 */
async function load(id: string): Promise<void> {
	// Changement de fiche : rien de la précédente ne doit subsister (formulaire
	// ouvert, messages, saisie de statut).
	test.value = null
	missing.value = false
	message.value = null
	historyOpen.value = false
	closeForm()
	try {
		const received = (await getJson<{ data: PenetrationTest }>(`/tests/${encodeURIComponent(id)}`)).data
		// Réponse d'une fiche quittée entre-temps : ignorée.
		if (id === props.id) {
			test.value = received
		}
	} catch (caught) {
		if (id !== props.id) {
			return
		}
		missing.value = caught instanceof ApiError && caught.status === 404
		error.value = missing.value ? null : t('auth.unexpected')
	}
}

/** Ouvre le formulaire, prérempli avec la fiche courante. */
function edit(): void {
	if (test.value) {
		form.value = {
			reference: test.value.reference,
			title: test.value.title,
			type: test.value.type,
			exposure: test.value.exposure,
			planned_start: toLocalInput(test.value.planned_start),
			planned_end: toLocalInput(test.value.planned_end),
		}
		openForm('edit')
	}
}

/**
 * Exécute une requête d'écriture, puis referme le formulaire et affiche la fiche
 * renvoyée et un message. En cas d'erreur, il reste ouvert, saisie à corriger.
 *
 * @param request Requête qui renvoie la fiche à jour.
 * @param done Message à annoncer en cas de succès.
 */
async function write(request: () => Promise<{ data: PenetrationTest }>, done: string): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	const id = props.id
	try {
		const received = (await request()).data
		if (id !== props.id) {
			return
		}
		test.value = received
		closeForm()
		message.value = done
		void context?.refresh()
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

/** Enregistre la fiche ; les dates sont converties en UTC. */
async function save(): Promise<void> {
	await write(() => patchJson<{ data: PenetrationTest }>(`/tests/${encodeURIComponent(props.id)}`, {
		...form.value,
		planned_start: fromLocalInput(form.value.planned_start),
		planned_end: fromLocalInput(form.value.planned_end),
	}), t('common.saved'))
}

/** Change le statut ; le changement entre dans l'historique. */
async function changeStatus(): Promise<void> {
	await write(() => postJson<{ data: PenetrationTest }>(`/tests/${encodeURIComponent(props.id)}/status`, {
		status: transition.value.status,
		comment: transition.value.comment || null,
	}), t('tests.statusChanged'))
}

/** Supprime le test après confirmation, puis revient à la liste. */
async function remove(): Promise<void> {
	if (!test.value || !globalThis.confirm(t('tests.confirmDelete', { reference: test.value.reference }))) {
		return
	}
	busy.value = true
	error.value = null
	try {
		await deleteJson(`/tests/${encodeURIComponent(props.id)}`)
		await router.push({ name: 'tests' })
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

watch(() => props.id, load, { immediate: true })
</script>

<template>
	<!-- Échec du chargement ; les messages de la fiche s'affichent dans son cadre. -->
	<p
		v-if="error && !test"
		role="alert"
	>
		{{ error }}
	</p>
	<template v-if="test">
		<RiskSummary :test-id="test.id">
			<section
				class="panel"
				aria-labelledby="test-fiche-titre"
			>
				<h3
					id="test-fiche-titre"
					class="panel-title"
				>
					{{ action === 'status' ? t('tests.changeStatus') : t('tests.sheet') }}
				</h3>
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
				<form
					v-if="action === 'edit'"
					v-focus-first
					@submit.prevent="save"
				>
					<div class="grid-2 fields">
						<div class="wide">
							<label for="test-reference">{{ t('tests.reference') }}</label>
							<input
								id="test-reference"
								v-model="form.reference"
								required
								maxlength="64"
							>
						</div>
						<div class="wide">
							<label for="test-titre">{{ t('tests.title') }}</label>
							<input
								id="test-titre"
								v-model="form.title"
								required
								maxlength="255"
							>
						</div>
						<div>
							<label for="test-type">{{ t('tests.type') }}</label>
							<select
								id="test-type"
								v-model="form.type"
							>
								<option
									v-for="type in TEST_TYPES"
									:key="type"
									:value="type"
								>
									{{ t(`tests.types.${type}`) }}
								</option>
							</select>
						</div>
						<div>
							<label for="test-exposition">{{ t('tests.exposure') }}</label>
							<select
								id="test-exposition"
								v-model="form.exposure"
							>
								<option
									v-for="exposure in TEST_EXPOSURES"
									:key="exposure"
									:value="exposure"
								>
									{{ t(`tests.exposures.${exposure}`) }}
								</option>
							</select>
						</div>
						<div>
							<label for="test-debut">{{ t('tests.plannedStart') }}</label>
							<input
								id="test-debut"
								v-model="form.planned_start"
								type="datetime-local"
							>
						</div>
						<div>
							<label for="test-fin">{{ t('tests.plannedEnd') }}</label>
							<input
								id="test-fin"
								v-model="form.planned_end"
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
								name="save"
								:busy="busy"
							/>{{ t('common.save') }}
						</button>
						<button
							type="button"
							class="quiet"
							@click="closeForm"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>
				<form
					v-else-if="action === 'status'"
					v-focus-first
					@submit.prevent="changeStatus"
				>
					<label for="test-nouveau-statut">{{ t('tests.newStatus') }}</label>
					<select
						id="test-nouveau-statut"
						v-model="transition.status"
						required
					>
						<option
							value=""
							disabled
						>
							{{ t('tests.chooseStatus') }}
						</option>
						<option
							v-for="status in targets"
							:key="status"
							:value="status"
						>
							{{ t(`tests.statuses.${status}`) }}
						</option>
					</select>
					<label for="test-commentaire">{{ t('tests.comment') }}</label>
					<textarea
						id="test-commentaire"
						v-model="transition.comment"
						maxlength="2000"
					/>
					<div
						v-if="transition.status === 'in_progress' && test.missing_authorizations.length > 0"
						class="warn"
						role="alert"
					>
						<p>{{ t('tests.missingAuthorizations') }}</p>
						<ul>
							<li
								v-for="resource in test.missing_authorizations"
								:key="resource.id"
							>
								{{ resource.label }}
							</li>
						</ul>
					</div>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="busy"
						>
							<ActionIcon
								name="status"
								:busy="busy"
							/>{{ t('tests.applyStatus') }}
						</button>
						<button
							type="button"
							class="quiet"
							@click="closeForm"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>
				<template v-else>
					<dl>
						<dt>{{ t('tests.organisation') }}</dt>
						<dd>
							<RouterLink :to="{ name: 'organisation', params: { id: test.tenant.id } }">
								{{ test.tenant.name }}
							</RouterLink>
						</dd>
						<dt>{{ t('tests.type') }}</dt>
						<dd class="sentence-case">
							{{ t(`tests.types.${test.type}`) }}
						</dd>
						<dt>{{ t('tests.exposure') }}</dt>
						<dd class="sentence-case">
							{{ t(`tests.exposures.${test.exposure}`) }}
						</dd>
						<dt>{{ t('tests.status') }}</dt>
						<dd>{{ t(`tests.statuses.${test.status}`) }}</dd>
						<dt>{{ t('tests.plannedStart') }}</dt>
						<dd class="sentence-case">
							{{ display(test.planned_start) }}
						</dd>
						<dt>{{ t('tests.plannedEnd') }}</dt>
						<dd class="sentence-case">
							{{ display(test.planned_end) }}
						</dd>
						<dt>{{ t('tests.createdBy') }}</dt>
						<!-- Un nom garde la casse saisie par son titulaire. -->
						<dd :class="{ 'sentence-case': test.created_by === null }">
							{{ test.created_by ?? t('common.none') }}
						</dd>
					</dl>
					<div
						v-if="test.can_manage || auth.user?.is_instance_admin"
						class="form-actions"
					>
						<template v-if="test.can_manage">
							<button
								type="button"
								class="quiet"
								@click="edit"
							>
								<ActionIcon name="edit" />{{ t('common.edit') }}
							</button>
							<button
								type="button"
								class="quiet"
								@click="openForm('status')"
							>
								<ActionIcon name="status" />{{ t('tests.openStatus') }}
							</button>
						</template>
						<button
							v-if="auth.user?.is_instance_admin"
							type="button"
							class="danger"
							:disabled="busy"
							@click="remove"
						>
							<ActionIcon
								name="delete"
								:busy="busy"
							/>{{ t('tests.delete') }}
						</button>
					</div>
				</template>
			</section>
		</RiskSummary>

		<TestTeam
			:test-id="test.id"
			:can-manage="test.can_manage"
		/>

		<TeamComments
			:subject="{ kind: 'test', id: test.id }"
			id-prefix="test-commentaires"
			:level="3"
		/>

		<ChangeHistory
			:test-id="test.id"
			type="test"
			:subject-id="test.id"
			:revision="historyRevision"
			id-prefix="test-modifications"
			:level="3"
		/>

		<section
			v-if="test.status_changes.length > 0"
			class="panel soft"
			aria-labelledby="test-historique-titre"
		>
			<h3
				id="test-historique-titre"
				class="panel-title"
			>
				{{ t('tests.history') }}
			</h3>
			<button
				type="button"
				class="link-button"
				:aria-expanded="historyOpen"
				:aria-controls="historyOpen ? 'test-historique-liste' : undefined"
				@click="historyOpen = !historyOpen"
			>
				{{ historyOpen ? t('tests.historyCollapse') : t('tests.historyExpand', test.status_changes.length) }}
			</button>
			<ul
				v-if="historyOpen"
				id="test-historique-liste"
			>
				<li
					v-for="(change, index) in test.status_changes"
					:key="index"
				>
					{{ historyLine(change) }}
				</li>
			</ul>
		</section>
	</template>
</template>

<style scoped>
/* Fiche en modification : champs courts deux par deux, chacun à la largeur de sa colonne. */
.fields {
	gap: 0.5lh 2ch;
	width: 100%;
}

.fields > .wide {
	grid-column: 1 / -1;
}

.fields input,
.fields select {
	width: 100%;
}
</style>
