<!--
	Changement de mot de passe (ged-chiffree-1, rotation de 13.02) : le Worker
	crypto vérifie le mot de passe actuel en ouvrant la copie 1, la rechiffre
	avec le nouveau et calcule les deux valeurs d'authentification. Seule la
	copie 1 change : fichiers, clé publique et clé de récupération restent.
	Le formulaire s'ouvre à la demande.
-->
<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { CryptoError } from '../crypto'
import { useAuthStore } from '../stores/auth'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import NewPasswordFields from './NewPasswordFields.vue'

const { t } = useI18n()
const auth = useAuthStore()

/** Vrai quand le formulaire est ouvert. */
const editing = ref(false)
const current = ref('')
const password = ref('')
const valid = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
const done = ref(false)

/**
 * Message lisible pour un échec du changement.
 *
 * @param caught Erreur levée.
 * @returns Le message traduit.
 */
function describe(caught: unknown): string {
	if (caught instanceof CryptoError) {
		if (caught.reason === 'wrong_secret') {
			return t('vault.wrongCurrent')
		}
		if (caught.reason === 'out_of_memory') {
			return t('auth.outOfMemory')
		}
	}
	if (caught instanceof ApiError) {
		return caught.firstMessage()
	}

	return t('auth.unexpected')
}

/** Ouvre le formulaire. */
function open(): void {
	done.value = false
	editing.value = true
}

/** Referme le formulaire et oublie la saisie. */
function close(): void {
	editing.value = false
	current.value = ''
	password.value = ''
	valid.value = false
	error.value = null
}

/** Change le mot de passe, referme le formulaire, puis efface les champs. */
async function submit(): Promise<void> {
	busy.value = true
	error.value = null
	done.value = false
	try {
		await auth.changePassword(current.value, password.value)
		close()
		done.value = true
	} catch (caught) {
		error.value = describe(caught)
	} finally {
		current.value = ''
		password.value = ''
		busy.value = false
	}
}
</script>

<template>
	<section
		class="panel"
		aria-labelledby="mot-de-passe-titre"
	>
		<h3
			id="mot-de-passe-titre"
			class="panel-title"
		>
			{{ t('vault.passwordHeading') }}
		</h3>
		<p
			v-if="done"
			role="status"
		>
			{{ t('vault.changed') }}
		</p>
		<button
			v-if="!editing"
			type="button"
			class="quiet"
			@click="open"
		>
			<ActionIcon name="edit" />{{ t('vault.openPassword') }}
		</button>
		<form
			v-else
			v-focus-first
			@submit.prevent="submit"
		>
			<p>{{ t('vault.passwordIntro') }}</p>
			<p>
				<label for="password-current">{{ t('vault.currentPassword') }}</label>
				<input
					id="password-current"
					v-model="current"
					type="password"
					autocomplete="current-password"
					required
				>
			</p>
			<NewPasswordFields
				v-model="password"
				v-model:valid="valid"
				id-prefix="password-change"
				:email="auth.user?.email ?? ''"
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
					:disabled="busy || !current || !valid"
				>
					<ActionIcon
						name="save"
						:busy="busy"
					/>{{ busy ? t('vault.changing') : t('vault.change') }}
				</button>
				<button
					type="button"
					class="quiet"
					:disabled="busy"
					@click="close"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>
	</section>
</template>
