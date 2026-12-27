<!--
	Équipe d'un test (engagement-9, 13.05) : chefs de projet et testeurs affectés,
	détenteurs des CEK des contenus chiffrés du test. Tous ceux qui voient le test
	lisent l'équipe et les empreintes des clés (vérification hors bande, 11.11) ;
	le chef de projet de l'organisation et l'administrateur affectent et retirent.
	L'affectation s'ouvre à la demande, si un compte peut être affecté.

	Retrait (ged-chiffree-9) : avant de confirmer, l'impact sur les contenus
	chiffrés est affiché ; si le membre est le dernier détenteur de documents,
	une confirmation explicite est exigée.
-->
<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { addMember, fetchCandidates, fetchMembers, groupFingerprint, removeMember, type TestMember, type TestMemberCandidate } from '../api/testMembers'
import { TEST_CONTEXT } from '../api/testContext'
import { fetchMemberDepartureImpact, type DepartureImpact as Impact } from '../api/departures'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import DepartureImpact from './DepartureImpact.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Vrai si l'utilisateur peut modifier l'équipe (chef de projet ou administrateur). */
	canManage: boolean
}>()

const { t } = useI18n()
/** Contexte du test : relu après un changement d'équipe (tâches à réattribuer, deroulement-2). */
const context = inject(TEST_CONTEXT, null)

const members = ref<TestMember[]>([])
/** Comptes affectables ; null tant qu'ils ne sont pas lus, pour ne pas annoncer à tort qu'il n'y en a pas. */
const candidates = ref<TestMemberCandidate[] | null>(null)
/** Vrai pendant l'affectation d'un membre, ouverte à la demande. */
const adding = ref(false)
const chosen = ref<number | ''>('')
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/**
 * Charge l'équipe et, pour un gestionnaire, les comptes affectables.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	error.value = null
	try {
		const [team, available] = await Promise.all([
			fetchMembers(testId),
			props.canManage ? fetchCandidates(testId) : Promise.resolve([]),
		])
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			members.value = team
			candidates.value = available
		}
	} catch {
		error.value = t('auth.unexpected')
	}
}

/**
 * Exécute une modification de l'équipe, puis recharge la liste.
 *
 * @param change Appel à l'API.
 * @param done Message annoncé en cas de succès.
 */
async function modify(change: () => Promise<unknown>, done: string): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		await change()
		message.value = done
		await load(props.testId)
		void context?.refresh()
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

/** Ouvre l'affectation ; les messages de l'action précédente ne la concernent pas. */
function openAdding(): void {
	adding.value = true
	message.value = null
	error.value = null
}

/** Referme l'affectation et oublie le compte choisi. */
function closeAdding(): void {
	adding.value = false
	chosen.value = ''
	error.value = null
}

/** Affecte le compte choisi. */
async function add(): Promise<void> {
	const userId = chosen.value
	if (userId === '') {
		return
	}
	await modify(() => addMember(props.testId, userId), t('team.added'))
	if (!error.value) {
		closeAdding()
	}
}

/** Membre dont le retrait est en préparation, impact lu et confirmation. */
const removing = ref<TestMember | null>(null)
const impact = ref<Impact | null>(null)
const confirmLastHolder = ref(false)

/** Vrai si le retrait peut être confirmé (impact lu, dernier détenteur confirmé). */
const canConfirmRemoval = computed(() => impact.value !== null
	&& (impact.value.sole_holder_documents.length === 0 || confirmLastHolder.value))

/**
 * Prépare le retrait d'un membre : lit l'impact sur les contenus chiffrés.
 *
 * @param member Membre à retirer.
 */
async function remove(member: TestMember): Promise<void> {
	// Un seul formulaire à la fois : l'affectation en cours est abandonnée.
	closeAdding()
	removing.value = member
	impact.value = null
	confirmLastHolder.value = false
	message.value = null
	try {
		impact.value = await fetchMemberDepartureImpact(props.testId, member.user_id)
	} catch {
		removing.value = null
		error.value = t('auth.unexpected')
	}
}

/** Abandonne le retrait en préparation. */
function cancelRemoval(): void {
	removing.value = null
	error.value = null
}

/** Retire le membre confirmé. */
async function confirmRemoval(): Promise<void> {
	const member = removing.value
	if (member === null || !canConfirmRemoval.value) {
		return
	}
	await modify(() => removeMember(props.testId, member.user_id, confirmLastHolder.value), t('team.removed'))
	if (!error.value) {
		removing.value = null
	}
}

watch(() => props.testId, load, { immediate: true })
</script>

<template>
	<section
		class="panel"
		aria-labelledby="test-equipe-titre"
	>
		<h3
			id="test-equipe-titre"
			class="panel-title"
		>
			{{ t('team.heading') }}
		</h3>
		<p>{{ t('team.explanation') }}</p>
		<table>
			<caption class="visually-hidden">
				{{ t('team.caption') }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('team.name') }}
					</th>
					<th scope="col">
						{{ t('team.role') }}
					</th>
					<th scope="col">
						{{ t('team.fingerprint') }}
					</th>
					<th
						v-if="canManage"
						scope="col"
					>
						<span class="visually-hidden">{{ t('team.actions') }}</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="member in members"
					:key="member.user_id"
				>
					<td>{{ member.name }}</td>
					<td class="sentence-case">
						{{ t(`roles.${member.role}`) }}
					</td>
					<td>
						<code v-if="member.key_fingerprint">{{ groupFingerprint(member.key_fingerprint) }}</code>
						<template v-else>
							{{ t('team.noKey') }}
						</template>
					</td>
					<td
						v-if="canManage"
						class="row-actions"
					>
						<button
							type="button"
							:disabled="busy"
							:aria-label="t('team.remove', { name: member.name })"
							@click="remove(member)"
						>
							<ActionIcon name="delete" />{{ t('team.removeButton') }}
						</button>
					</td>
				</tr>
			</tbody>
		</table>
		<!-- Sous le tableau : près des formulaires, même pour une équipe nombreuse. -->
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
			v-if="removing"
			v-focus-first
			class="panel"
			role="alertdialog"
			aria-labelledby="test-equipe-retrait-titre"
			@submit.prevent="confirmRemoval"
		>
			<h4 id="test-equipe-retrait-titre">
				{{ t('team.removeHeading', { name: removing.name }) }}
			</h4>
			<DepartureImpact
				v-model="confirmLastHolder"
				:impact="impact"
			/>
			<div class="form-actions">
				<button
					type="submit"
					class="danger"
					:disabled="busy || !canConfirmRemoval"
				>
					<ActionIcon
						name="delete"
						:busy="busy"
					/>{{ t('team.confirmRemoveButton') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="cancelRemoval"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>
		<p v-if="canManage && candidates?.length === 0">
			{{ t('team.noCandidate') }}
		</p>
		<button
			v-if="canManage && candidates?.length && !adding && !removing"
			type="button"
			class="quiet"
			@click="openAdding"
		>
			<ActionIcon name="create" />{{ t('team.open') }}
		</button>
		<form
			v-if="canManage && adding"
			v-focus-first
			@submit.prevent="add"
		>
			<label for="test-equipe-ajout">{{ t('team.addLabel') }}</label>
			<select
				id="test-equipe-ajout"
				v-model="chosen"
				required
			>
				<option
					value=""
					disabled
				>
					{{ t('team.choose') }}
				</option>
				<option
					v-for="candidate in candidates"
					:key="candidate.user_id"
					:value="candidate.user_id"
				>
					{{ t('team.candidate', { name: candidate.name, role: t(`roles.${candidate.role}`) }) }}
				</option>
			</select>
			<div class="form-actions">
				<button
					type="submit"
					:disabled="busy || chosen === ''"
				>
					<ActionIcon
						name="create"
						:busy="busy"
					/>{{ t('team.add') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="closeAdding"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>
	</section>
</template>
