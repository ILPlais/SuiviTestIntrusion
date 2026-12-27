<!--
	Profil du compte connecté (engagement-1, 11.05, références « Testeur
	d'intrusion ») : nom, poste et présentation, affichés puis modifiés à la
	demande. L'adresse e-mail, qui entre dans la valeur d'authentification
	(13.03), n'est pas modifiable ici.
-->
<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, patchJson } from '../api/client'
import MarkdownField from '../components/MarkdownField.vue'
import MarkdownView from '../render/MarkdownView.vue'
import { type CurrentUser, useAuthStore } from '../stores/auth'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from '../components/ActionIcon.vue'

const { t } = useI18n()
const auth = useAuthStore()

const form = ref({ name: '', job_title: '', presentation: '' })
const editing = ref(false)
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/** Ouvre le formulaire, prérempli avec le profil courant. */
function edit(): void {
	form.value = {
		name: auth.user?.name ?? '',
		job_title: auth.user?.job_title ?? '',
		presentation: auth.user?.presentation ?? '',
	}
	editing.value = true
	message.value = null
	error.value = null
}

/** Referme le formulaire sans enregistrer. */
function cancel(): void {
	editing.value = false
	error.value = null
}

/** Enregistre le profil et met à jour le compte affiché. */
async function save(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		auth.user = await patchJson<CurrentUser>('/user/profile', {
			name: form.value.name,
			job_title: form.value.job_title || null,
			presentation: form.value.presentation || null,
		})
		editing.value = false
		message.value = t('common.saved')
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<h2>{{ t('profile.heading') }}</h2>
	<p
		v-if="message"
		role="status"
	>
		{{ message }}
	</p>
	<form
		v-if="editing"
		v-focus-first
		@submit.prevent="save"
	>
		<p>{{ t('profile.email', { email: auth.user?.email ?? '' }) }}</p>
		<label for="profil-nom">{{ t('profile.name') }}</label>
		<input
			id="profil-nom"
			v-model="form.name"
			required
			maxlength="255"
		>
		<label for="profil-poste">{{ t('profile.jobTitle') }}</label>
		<input
			id="profil-poste"
			v-model="form.job_title"
			maxlength="255"
		>
		<MarkdownField
			v-model="form.presentation"
			:label="t('profile.presentation')"
		/>
		<p
			v-if="error"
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
					name="save"
					:busy="busy"
				/>{{ t('common.save') }}
			</button>
			<button
				type="button"
				class="quiet"
				@click="cancel"
			>
				<ActionIcon name="cancel" />{{ t('common.cancel') }}
			</button>
		</div>
	</form>
	<template v-else-if="auth.user">
		<dl>
			<dt>{{ t('auth.email') }}</dt>
			<dd>{{ auth.user.email }}</dd>
			<dt>{{ t('profile.name') }}</dt>
			<dd>{{ auth.user.name }}</dd>
			<dt>{{ t('profile.jobTitle') }}</dt>
			<dd>{{ auth.user.job_title ?? t('common.none') }}</dd>
		</dl>
		<template v-if="auth.user.presentation">
			<h3>{{ t('profile.presentation') }}</h3>
			<MarkdownView :source="auth.user.presentation" />
		</template>
		<button
			type="button"
			class="quiet"
			@click="edit"
		>
			<ActionIcon name="edit" />{{ t('common.edit') }}
		</button>
	</template>
</template>
