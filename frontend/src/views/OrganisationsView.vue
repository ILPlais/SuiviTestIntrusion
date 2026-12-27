<!--
	Organisations clientes accessibles (engagement-1, identite-5) : liste avec le
	rôle de l'utilisateur dans chacune ; un administrateur d'instance en crée,
	par un formulaire ouvert à la demande.
-->
<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ApiError, getJson, postJson } from '../api/client'
import type { Organisation } from '../api/organisations'
import { useAuthStore } from '../stores/auth'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from '../components/ActionIcon.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()

const organisations = ref<Organisation[] | null>(null)
/** Vrai quand le formulaire de création est ouvert ; son erreur s'affiche avec lui. */
const creating = ref(false)
const createError = ref<string | null>(null)
const name = ref('')
const busy = ref(false)
const error = ref<string | null>(null)

/** Charge la première tranche des organisations, triées par nom. */
async function load(): Promise<void> {
	try {
		organisations.value = (await getJson<{ data: Organisation[] }>('/tenants?sort=name&order=asc&limit=200')).data
	} catch {
		error.value = t('auth.unexpected')
	}
}

/** Referme le formulaire de création et oublie la saisie. */
function closeForm(): void {
	creating.value = false
	createError.value = null
	name.value = ''
}

/** Crée une organisation puis ouvre sa fiche pour la compléter. */
async function create(): Promise<void> {
	busy.value = true
	createError.value = null
	try {
		const created = await postJson<{ data: Organisation }>('/tenants', { name: name.value })
		await router.push({ name: 'organisation', params: { id: created.data.id } })
	} catch (caught) {
		createError.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

onMounted(load)
</script>

<template>
	<div class="toolbar">
		<h2>{{ t('organisations.heading') }}</h2>
		<span class="spacer" />
		<button
			v-if="auth.user?.is_instance_admin && !creating"
			type="button"
			@click="creating = true"
		>
			<ActionIcon name="create" />{{ t('organisations.open') }}
		</button>
	</div>
	<p
		v-if="error"
		role="alert"
	>
		{{ error }}
	</p>
	<form
		v-if="creating"
		v-focus-first
		class="panel"
		@submit.prevent="create"
	>
		<h3 class="panel-title">
			{{ t('organisations.open') }}
		</h3>
		<label for="nouvelle-organisation">{{ t('organisations.name') }}</label>
		<input
			id="nouvelle-organisation"
			v-model="name"
			required
			maxlength="255"
		>
		<p
			v-if="createError"
			role="alert"
		>
			{{ createError }}
		</p>
		<div class="form-actions">
			<button
				type="submit"
				:disabled="busy"
			>
				<ActionIcon
					name="create"
					:busy="busy"
				/>{{ t('organisations.create') }}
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
	<p v-if="organisations === null">
		<LoadingThrobber
			:label="t('common.loading')"
			visible-label
		/>
	</p>
	<p v-else-if="organisations.length === 0">
		{{ t('organisations.empty') }}
	</p>
	<ul v-else>
		<li
			v-for="organisation in organisations"
			:key="organisation.id"
		>
			<RouterLink :to="{ name: 'organisation', params: { id: organisation.id } }">
				{{ organisation.name }}
			</RouterLink>
			<span v-if="organisation.role">{{ t('organisations.roleSuffix', { role: t(`roles.${organisation.role}`) }) }}</span>
		</li>
	</ul>
</template>
