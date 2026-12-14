<!--
	Équipe d'un test (engagement-9, 13.05) : chefs de projet et testeurs affectés,
	détenteurs des CEK des contenus chiffrés du test. Tous ceux qui voient le test
	lisent l'équipe et les empreintes des clés (vérification hors bande, 11.11) ;
	le chef de projet de l'organisation et l'administrateur affectent et retirent.
-->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { addMember, fetchCandidates, fetchMembers, groupFingerprint, removeMember, type TestMember, type TestMemberCandidate } from '../api/testMembers'
import ActionIcon from './ActionIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Vrai si l'utilisateur peut modifier l'équipe (chef de projet ou administrateur). */
	canManage: boolean
}>()

const { t } = useI18n()

const members = ref<TestMember[]>([])
const candidates = ref<TestMemberCandidate[]>([])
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
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

/** Affecte le compte choisi. */
async function add(): Promise<void> {
	const userId = chosen.value
	if (userId === '') {
		return
	}
	await modify(() => addMember(props.testId, userId), t('team.added'))
	if (!error.value) {
		chosen.value = ''
	}
}

/**
 * Retire un membre après confirmation.
 *
 * @param member Membre à retirer.
 */
async function remove(member: TestMember): Promise<void> {
	if (!globalThis.confirm(t('team.confirmRemove', { name: member.name }))) {
		return
	}
	await modify(() => removeMember(props.testId, member.user_id), t('team.removed'))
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
					<td>{{ t(`roles.${member.role}`) }}</td>
					<td>
						<code v-if="member.key_fingerprint">{{ groupFingerprint(member.key_fingerprint) }}</code>
						<template v-else>
							{{ t('team.noKey') }}
						</template>
					</td>
					<td v-if="canManage">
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
		<form
			v-if="canManage"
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
					{{ candidates.length ? t('team.choose') : t('team.noCandidate') }}
				</option>
				<option
					v-for="candidate in candidates"
					:key="candidate.user_id"
					:value="candidate.user_id"
				>
					{{ t('team.candidate', { name: candidate.name, role: t(`roles.${candidate.role}`) }) }}
				</option>
			</select>
			<button
				type="submit"
				:disabled="busy || chosen === ''"
			>
				<ActionIcon
					name="create"
					:busy="busy"
				/>{{ t('team.add') }}
			</button>
		</form>
	</section>
</template>
