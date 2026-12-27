<!--
	Administration des utilisateurs (identite-7, écran 16 de 15.01, 11.06).

	- Onglet Utilisateurs (administrateurs d'instance) : état de chaque compte
	  (actif, invité, verrouillé, désactivé), désactivation et réactivation,
	  déverrouillage anticipé, lien de réinitialisation du mot de passe,
	  suppression d'un compte désactivé après saisie de « SUPPRIMER ».
	- Désactivation, confirmée au-dessus du tableau : simple (départ, absence) ou
	  pour incident, qui retire aussitôt les accès aux contenus chiffrés.
	- Départ (ged-chiffree-9) : avant la suppression ou la désactivation pour
	  incident, l'impact sur les contenus chiffrés est affiché (tests ouverts,
	  tests validés, documents à détenteur unique, à confirmer explicitement).
	- Onglet Invitations : invitations en attente, renvoi (nouveau lien) et
	  annulation. Un chef de projet n'a que cette liste, sans onglets, et n'y
	  voit que ses invitations.
	- Invitation : formulaire ouvert à la demande, au-dessus des listes. Un chef
	  de projet n'invite que des clients finaux de ses organisations.

	Aucun e-mail n'est envoyé en V1 : chaque lien émis s'affiche une seule fois,
	à transmettre par un autre canal.
-->
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
	cancelInvitation,
	deactivateForIncident,
	deleteUser,
	invite,
	issuePasswordReset,
	listInvitations,
	listUsers,
	resendInvitation,
	userAction,
	type Invitation,
	type ManagedUser,
} from '../api/accounts'
import { ApiError, getJson } from '../api/client'
import { fetchUserDepartureImpact, type DepartureImpact as Impact } from '../api/departures'
import type { Organisation, OrganisationRole } from '../api/organisations'
import { useAuthStore } from '../stores/auth'
import { formatDateTime } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from '../components/ActionIcon.vue'
import DepartureImpact from '../components/DepartureImpact.vue'
import IssuedLink from '../components/IssuedLink.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'

/** Mot à saisir pour confirmer une suppression (maquette 16). */
const CONFIRMATION_WORD = 'SUPPRIMER'

const { t, locale } = useI18n()
const auth = useAuthStore()

const isAdmin = computed(() => auth.user?.is_instance_admin === true)
const tab = ref<'users' | 'invitations'>(isAdmin.value ? 'users' : 'invitations')
const users = ref<ManagedUser[] | null>(null)
const invitations = ref<Invitation[] | null>(null)
const organisations = ref<Organisation[]>([])
const busy = ref<string | null>(null)
const error = ref<string | null>(null)
/** Dernier lien émis, affiché une seule fois. */
const issued = ref<{ link: string, intro: string } | null>(null)

/** Formulaire d'invitation, ouvert à la demande. */
const inviting = ref(false)
const form = ref({ email: '', name: '', tenantId: '', role: 'client' as OrganisationRole, admin: false })
/** Compte dont la suppression ou la désactivation est en cours de confirmation. */
const leaving = ref<ManagedUser | null>(null)
const departure = ref<'delete' | 'deactivate'>('delete')
/** Vrai pour une désactivation pour incident : accès aux contenus chiffrés retirés aussitôt. */
const incident = ref(false)
const confirmation = ref('')
/** Impact du départ sur les contenus chiffrés (ged-chiffree-9) et confirmation du dernier détenteur. */
const impact = ref<Impact | null>(null)
const confirmLastHolder = ref(false)

/** Vrai si le départ touche aux clés, donc aux contenus chiffrés : une désactivation simple les garde. */
const losesKeys = computed(() => departure.value === 'delete' || incident.value)

/** Vrai si le départ peut être confirmé : impact lu, mot saisi, dernier détenteur confirmé. */
const canConfirmDeparture = computed(() => !losesKeys.value || (impact.value !== null
	&& (departure.value === 'deactivate' || confirmation.value === CONFIRMATION_WORD)
	&& (impact.value.sole_holder_documents.length === 0 || confirmLastHolder.value)))

/** Organisations où l'on peut inviter : toutes pour un administrateur, celles où l'on est chef de projet sinon. */
const invitableOrganisations = computed(() => organisations.value.filter((organisation) => isAdmin.value || organisation.role === 'project_manager'))
/** Rôles proposés : un chef de projet n'invite que des clients finaux. */
const roles = computed<OrganisationRole[]>(() => (isAdmin.value ? ['project_manager', 'tester', 'client'] : ['client']))

/**
 * Message lisible d'une erreur d'API.
 *
 * @param caught Erreur levée.
 * @returns Le message traduit.
 */
function describe(caught: unknown): string {
	return caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
}

/**
 * Date lisible, ou chaîne vide.
 *
 * @param iso Date ISO 8601, ou null.
 * @returns La date formatée.
 */
function when(iso: string | null): string {
	return iso ? formatDateTime(iso, locale.value) ?? '' : ''
}

/** Charge les comptes (administrateurs), les invitations et les organisations. */
async function load(): Promise<void> {
	try {
		const [loadedInvitations, loadedOrganisations] = await Promise.all([
			listInvitations(),
			getJson<{ data: Organisation[] }>('/tenants?sort=name&order=asc&limit=200'),
		])
		invitations.value = loadedInvitations
		organisations.value = loadedOrganisations.data
		form.value.tenantId ||= invitableOrganisations.value[0]?.id ?? ''
		if (isAdmin.value) {
			users.value = await listUsers()
		}
	} catch (caught) {
		error.value = describe(caught)
	}
}

/**
 * Affiche un onglet et relit les listes : un compte invité a pu s'activer entre-temps.
 *
 * @param name Onglet à afficher.
 */
async function selectTab(name: 'users' | 'invitations'): Promise<void> {
	closeDeparture()
	tab.value = name
	await load()
}

/** Referme le formulaire d'invitation et oublie la saisie. */
function closeInvitation(): void {
	inviting.value = false
	form.value = { email: '', name: '', tenantId: invitableOrganisations.value[0]?.id ?? '', role: 'client', admin: false }
	error.value = null
}

/** Ouvre le formulaire d'invitation, à la place d'une confirmation de départ. */
function openInvitation(): void {
	closeDeparture()
	issued.value = null
	inviting.value = true
}

/** Referme la confirmation de départ. */
function closeDeparture(): void {
	leaving.value = null
	confirmation.value = ''
	error.value = null
}

/**
 * Exécute une action, puis recharge les listes ; l'erreur s'affiche dans la page.
 *
 * @param key Identifiant de l'action en cours (bouton occupé).
 * @param action Action à exécuter.
 */
async function run(key: string, action: () => Promise<void>): Promise<void> {
	busy.value = key
	error.value = null
	try {
		await action()
		await load()
	} catch (caught) {
		error.value = describe(caught)
	} finally {
		busy.value = null
	}
}

/** Envoie l'invitation et affiche son lien, ou le rattachement direct d'un compte actif. */
async function submitInvitation(): Promise<void> {
	const email = form.value.email.trim()
	await run('invite', async () => {
		const request = form.value.admin
			? { email, name: form.value.name || undefined, is_instance_admin: true }
			: { email, name: form.value.name || undefined, tenant_id: form.value.tenantId, role: form.value.role }
		const result = await invite(request)
		issued.value = result.link
			? { link: result.link, intro: t('accounts.invitationLink', { email, date: when(result.data.expires_at) }) }
			: { link: '', intro: t('accounts.attached', { email }) }
		closeInvitation()
	})
}

/**
 * Renvoie une invitation : le nouveau lien remplace l'ancien.
 *
 * @param invitation Invitation en attente.
 */
async function resend(invitation: Invitation): Promise<void> {
	await run(`resend-${invitation.id}`, async () => {
		const result = await resendInvitation(invitation.id)
		issued.value = { link: result.link, intro: t('accounts.invitationLink', { email: invitation.email, date: when(result.data.expires_at) }) }
	})
}

/**
 * Émet un lien de réinitialisation du mot de passe.
 *
 * @param user Compte actif avec coffre.
 */
async function reset(user: ManagedUser): Promise<void> {
	await run(`reset-${user.id}`, async () => {
		const result = await issuePasswordReset(user.id)
		issued.value = { link: result.link, intro: t('accounts.resetLink', { email: user.email, date: when(result.expires_at) }) }
	})
}

/**
 * Lit l'impact du départ sur les contenus chiffrés. En cas d'échec, un départ
 * qui en dépend ne peut pas être confirmé : la suppression est refermée, la
 * désactivation redevient simple.
 *
 * @param user Compte visé.
 */
async function loadImpact(user: ManagedUser): Promise<void> {
	impact.value = null
	confirmLastHolder.value = false
	try {
		const received = await fetchUserDepartureImpact(user.id)
		// Réponse d'une confirmation quittée entre-temps : ignorée.
		if (leaving.value?.id === user.id) {
			impact.value = received
		}
	} catch (caught) {
		if (leaving.value?.id === user.id) {
			if (departure.value === 'delete') {
				leaving.value = null
			}
			incident.value = false
			error.value = describe(caught)
		}
	}
}

/**
 * Prépare la suppression ou la désactivation d'un compte, à confirmer.
 *
 * @param user Compte visé.
 * @param mode Suppression ou désactivation.
 */
async function prepareDeparture(user: ManagedUser, mode: 'delete' | 'deactivate'): Promise<void> {
	closeInvitation()
	closeDeparture()
	leaving.value = user
	departure.value = mode
	incident.value = false
	if (mode === 'delete') {
		await loadImpact(user)
	}
}

/** Supprime ou désactive le compte confirmé. */
async function confirmDeparture(): Promise<void> {
	const target = leaving.value
	if (!target || !canConfirmDeparture.value) {
		return
	}
	await run(`${departure.value}-${target.id}`, async () => {
		if (departure.value === 'delete') {
			await deleteUser(target.id, confirmLastHolder.value)
		} else if (incident.value) {
			await deactivateForIncident(target.id, confirmLastHolder.value)
		} else {
			await userAction(target.id, 'deactivate')
		}
		closeDeparture()
	})
}

onMounted(load)
</script>

<template>
	<div class="toolbar">
		<h2>{{ isAdmin ? t('accounts.heading') : t('nav.invitations') }}</h2>
		<span class="spacer" />
		<button
			v-if="!inviting"
			type="button"
			@click="openInvitation"
		>
			<ActionIcon name="create" />{{ t('accounts.openInvite') }}
		</button>
	</div>

	<form
		v-if="inviting"
		v-focus-first
		class="panel"
		@submit.prevent="submitInvitation"
	>
		<h3 class="panel-title">
			{{ t('accounts.invite') }}
		</h3>
		<label for="invitation-email">{{ t('auth.email') }}</label>
		<input
			id="invitation-email"
			v-model="form.email"
			type="email"
			required
			maxlength="255"
			autocomplete="off"
		>
		<label for="invitation-nom">{{ t('accounts.nameOptional') }}</label>
		<input
			id="invitation-nom"
			v-model="form.name"
			maxlength="255"
			autocomplete="off"
		>
		<div
			v-if="isAdmin"
			class="checks"
		>
			<label>
				<input
					v-model="form.admin"
					type="checkbox"
				>
				{{ t('accounts.inviteAdmin') }}
			</label>
		</div>
		<template v-if="!form.admin">
			<label for="invitation-organisation">{{ t('accounts.organisation') }}</label>
			<select
				id="invitation-organisation"
				v-model="form.tenantId"
				required
			>
				<option
					v-for="organisation in invitableOrganisations"
					:key="organisation.id"
					:value="organisation.id"
				>
					{{ organisation.name }}
				</option>
			</select>
			<label for="invitation-role">{{ t('accounts.role') }}</label>
			<select
				id="invitation-role"
				v-model="form.role"
			>
				<option
					v-for="role in roles"
					:key="role"
					:value="role"
				>
					{{ t(`roles.${role}`) }}
				</option>
			</select>
		</template>
		<p
			v-if="error"
			role="alert"
		>
			{{ error }}
		</p>
		<div class="form-actions">
			<button
				type="submit"
				:disabled="busy !== null"
			>
				<ActionIcon
					name="create"
					:busy="busy === 'invite'"
				/>{{ t('accounts.sendInvitation') }}
			</button>
			<button
				type="button"
				class="quiet"
				@click="closeInvitation"
			>
				<ActionIcon name="cancel" />{{ t('common.cancel') }}
			</button>
		</div>
	</form>

	<p
		v-if="error && !inviting && !leaving"
		role="alert"
	>
		{{ error }}
	</p>
	<IssuedLink
		v-if="issued?.link"
		:key="issued.link"
		v-focus-first
		:link="issued.link"
		:intro="issued.intro"
	/>
	<p
		v-else-if="issued"
		role="status"
	>
		{{ issued.intro }}
	</p>

	<div
		v-if="isAdmin"
		class="tabs"
		role="tablist"
		:aria-label="t('accounts.tabsLabel')"
	>
		<button
			type="button"
			role="tab"
			:aria-selected="tab === 'users'"
			@click="selectTab('users')"
		>
			{{ t('accounts.usersTab', { count: users?.length ?? 0 }) }}
		</button>
		<button
			type="button"
			role="tab"
			:aria-selected="tab === 'invitations'"
			@click="selectTab('invitations')"
		>
			{{ t('accounts.invitationsTab', { count: invitations?.length ?? 0 }) }}
		</button>
	</div>

	<section
		v-if="tab === 'users' && isAdmin"
		role="tabpanel"
		:aria-label="t('accounts.usersHeading')"
	>
		<form
			v-if="leaving"
			:key="`${departure}-${leaving.id}`"
			v-focus-first
			class="panel"
			role="alertdialog"
			aria-labelledby="depart-titre"
			@submit.prevent="confirmDeparture"
		>
			<h3
				id="depart-titre"
				class="panel-title"
			>
				{{ t(departure === 'delete' ? 'accounts.deleteHeading' : 'accounts.deactivateHeading', { name: leaving.name }) }}
			</h3>
			<fieldset v-if="departure === 'deactivate'">
				<legend>{{ t('accounts.deactivateReason') }}</legend>
				<div class="checks">
					<label>
						<input
							v-model="incident"
							type="radio"
							name="depart-motif"
							:value="false"
						>
						{{ t('accounts.deactivateSimple') }}
					</label>
					<label>
						<input
							v-model="incident"
							type="radio"
							name="depart-motif"
							:value="true"
							@change="loadImpact(leaving)"
						>
						{{ t('accounts.deactivateIncident') }}
					</label>
				</div>
			</fieldset>
			<p>{{ t(departure === 'delete' ? 'accounts.deleteWarning' : incident ? 'accounts.incidentWarning' : 'accounts.deactivateWarning') }}</p>
			<DepartureImpact
				v-if="losesKeys"
				v-model="confirmLastHolder"
				:impact="impact"
				:incident="incident"
			/>
			<template v-if="departure === 'delete'">
				<label for="suppression-confirmation">{{ t('accounts.deleteConfirm', { word: CONFIRMATION_WORD }) }}</label>
				<input
					id="suppression-confirmation"
					v-model="confirmation"
					autocomplete="off"
				>
			</template>
			<p
				v-if="error"
				role="alert"
			>
				{{ error }}
			</p>
			<div class="form-actions">
				<button
					type="submit"
					:class="{ danger: losesKeys }"
					:disabled="!canConfirmDeparture || busy !== null"
				>
					<ActionIcon
						:name="departure === 'delete' ? 'delete' : 'cancel'"
						:busy="busy === `${departure}-${leaving.id}`"
					/>{{ t(departure === 'delete' ? 'accounts.deleteForever' : incident ? 'accounts.incidentConfirm' : 'accounts.deactivateConfirm') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="closeDeparture"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>

		<p v-if="users === null">
			<LoadingThrobber
				:label="t('common.loading')"
				visible-label
			/>
		</p>
		<table v-else>
			<thead>
				<tr>
					<th scope="col">
						{{ t('accounts.name') }}
					</th>
					<th scope="col">
						{{ t('auth.email') }}
					</th>
					<th scope="col">
						{{ t('nav.organisations') }}
					</th>
					<th scope="col">
						{{ t('accounts.status') }}
					</th>
					<th scope="col">
						{{ t('accounts.twoFactor') }}
					</th>
					<th scope="col">
						{{ t('accounts.actions') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="user in users"
					:key="user.id"
					:data-email="user.email"
				>
					<td>
						{{ user.name }}
						<small v-if="user.is_instance_admin">{{ t('accounts.admin') }}</small>
					</td>
					<td>{{ user.email }}</td>
					<td>
						<ul>
							<li
								v-for="tenant in user.tenants"
								:key="tenant.id"
							>
								{{ tenant.name }} ({{ t(`roles.${tenant.role}`) }})
							</li>
						</ul>
					</td>
					<td>
						{{ t(`accounts.statuses.${user.status}`) }}
						<small v-if="user.status === 'locked' && user.locked_until">{{ t('accounts.lockedUntil', { date: when(user.locked_until) }) }}</small>
					</td>
					<td>{{ user.two_factor_enabled ? t('accounts.yes') : t('accounts.no') }}</td>
					<td class="row-actions">
						<template v-if="user.status === 'active' || user.status === 'locked'">
							<button
								v-if="user.status === 'locked'"
								type="button"
								:disabled="busy !== null"
								@click="run(`unlock-${user.id}`, async () => { await userAction(user.id, 'unlock') })"
							>
								<ActionIcon
									name="key"
									:busy="busy === `unlock-${user.id}`"
								/>{{ t('accounts.unlock') }}
							</button>
							<button
								v-if="user.has_vault"
								type="button"
								:disabled="busy !== null"
								@click="reset(user)"
							>
								<ActionIcon
									name="recovery"
									:busy="busy === `reset-${user.id}`"
								/>{{ t('accounts.resetPassword') }}
							</button>
							<button
								v-if="user.id !== auth.user?.id"
								type="button"
								:disabled="busy !== null"
								@click="prepareDeparture(user, 'deactivate')"
							>
								<ActionIcon name="cancel" />{{ t('accounts.deactivate') }}
							</button>
						</template>
						<template v-else-if="user.status === 'deactivated'">
							<button
								type="button"
								:disabled="busy !== null"
								@click="run(`reactivate-${user.id}`, async () => { await userAction(user.id, 'reactivate') })"
							>
								<ActionIcon
									name="refresh"
									:busy="busy === `reactivate-${user.id}`"
								/>{{ t('accounts.reactivate') }}
							</button>
							<button
								type="button"
								:disabled="busy !== null"
								@click="prepareDeparture(user, 'delete')"
							>
								<ActionIcon name="delete" />{{ t('accounts.delete') }}
							</button>
						</template>
						<small v-else-if="user.activation_expires_at">{{ t('accounts.invitedUntil', { date: when(user.activation_expires_at) }) }}</small>
					</td>
				</tr>
			</tbody>
		</table>
	</section>

	<section
		v-if="tab === 'invitations'"
		:role="isAdmin ? 'tabpanel' : undefined"
		:aria-label="t('accounts.invitationsHeading')"
	>
		<p v-if="invitations === null">
			<LoadingThrobber
				:label="t('common.loading')"
				visible-label
			/>
		</p>
		<p v-else-if="invitations.length === 0">
			{{ t('accounts.noInvitation') }}
		</p>
		<table v-else>
			<thead>
				<tr>
					<th scope="col">
						{{ t('auth.email') }}
					</th>
					<th scope="col">
						{{ t('accounts.target') }}
					</th>
					<th scope="col">
						{{ t('accounts.expires') }}
					</th>
					<th scope="col">
						{{ t('accounts.invitedBy') }}
					</th>
					<th scope="col">
						{{ t('accounts.actions') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="invitation in invitations"
					:key="invitation.id"
					:data-email="invitation.email"
				>
					<td>{{ invitation.email }}</td>
					<td>
						<template v-if="invitation.tenant && invitation.role">
							{{ invitation.tenant.name }} ({{ t(`roles.${invitation.role}`) }})
						</template>
						<template v-if="invitation.is_instance_admin">
							{{ t('accounts.admin') }}
						</template>
					</td>
					<td>{{ invitation.status === 'expired' ? t('accounts.expired') : when(invitation.expires_at) }}</td>
					<td>{{ invitation.invited_by?.name ?? '' }}</td>
					<td class="row-actions">
						<button
							type="button"
							:disabled="busy !== null"
							@click="resend(invitation)"
						>
							<ActionIcon
								name="refresh"
								:busy="busy === `resend-${invitation.id}`"
							/>{{ t('accounts.resend') }}
						</button>
						<button
							type="button"
							:disabled="busy !== null"
							@click="run(`cancel-${invitation.id}`, () => cancelInvitation(invitation.id))"
						>
							<ActionIcon
								name="cancel"
								:busy="busy === `cancel-${invitation.id}`"
							/>{{ t('accounts.cancelInvitation') }}
						</button>
					</td>
				</tr>
			</tbody>
		</table>
	</section>
</template>
