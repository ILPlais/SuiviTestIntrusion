<!--
	Sécurité du compte (identite-3) : activation de la double authentification
	(QR code dessiné localement dans un canvas, clé affichée pour une saisie à la
	main), codes de secours affichés une seule fois, renouvellement et désactivation,
	dont le code n'est demandé qu'une fois l'action choisie.
	Le QR code n'utilise ni service tiers ni URL data: (CSP de 13.04).
	Suivis du coffre de clés et du changement de mot de passe (ged-chiffree-1).
-->
<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import QRCode from 'qrcode'
import { ApiError, deleteJson, postJson } from '../api/client'
import { useAuthStore } from '../stores/auth'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from '../components/ActionIcon.vue'
import PasswordChangeForm from '../components/PasswordChangeForm.vue'
import VaultPanel from '../components/VaultPanel.vue'

const { t } = useI18n()
const auth = useAuthStore()

const enrollment = ref<{ secret: string, otpauth_url: string } | null>(null)
const recoveryCodes = ref<string[] | null>(null)
/** Action à confirmer par un code, ou null : un seul formulaire à la fois. */
const action = ref<'regenerate' | 'disable' | null>(null)
const code = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const canvas = ref<HTMLCanvasElement | null>(null)

/** Referme le formulaire ouvert (activation, renouvellement ou désactivation) et oublie la saisie. */
function cancel(): void {
	enrollment.value = null
	action.value = null
	code.value = ''
	error.value = null
}

/**
 * Exécute une action de l'API en gérant l'état d'attente et les erreurs.
 *
 * @param call Appel à l'API.
 */
async function run(call: () => Promise<void>): Promise<void> {
	busy.value = true
	error.value = null
	try {
		await call()
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		code.value = ''
		busy.value = false
	}
}

/**
 * Démarre l'enrôlement et dessine le QR code.
 *
 * @returns La promesse de l'action.
 */
function start(): Promise<void> {
	return run(async () => {
		enrollment.value = await postJson<{ secret: string, otpauth_url: string }>('/user/two-factor')
		await nextTick()
		if (canvas.value) {
			await QRCode.toCanvas(canvas.value, enrollment.value.otpauth_url, { width: 220, margin: 2 })
		}
	})
}

/**
 * Confirme l'enrôlement par un premier code ; affiche les codes de secours.
 *
 * @returns La promesse de l'action.
 */
function confirm(): Promise<void> {
	return run(async () => {
		const response = await postJson<{ recovery_codes: string[] }>('/user/two-factor/confirm', { code: code.value })
		recoveryCodes.value = response.recovery_codes
		enrollment.value = null
		await auth.fetchUser()
	})
}

/**
 * Remplace les codes de secours.
 *
 * @returns La promesse de l'action.
 */
function regenerate(): Promise<void> {
	return run(async () => {
		recoveryCodes.value = (await postJson<{ recovery_codes: string[] }>('/user/two-factor/recovery-codes', { code: code.value })).recovery_codes
		action.value = null
	})
}

/**
 * Désactive la double authentification.
 *
 * @returns La promesse de l'action.
 */
function disable(): Promise<void> {
	return run(async () => {
		await deleteJson('/user/two-factor', { code: code.value })
		action.value = null
		await auth.fetchUser()
	})
}

/**
 * Confirme l'action choisie avec le code saisi.
 *
 * @returns La promesse de l'action.
 */
function submitAction(): Promise<void> {
	return action.value === 'disable' ? disable() : regenerate()
}
</script>

<template>
	<section
		class="security"
		aria-labelledby="security-heading"
	>
		<h2 id="security-heading">
			{{ t('security.heading') }}
		</h2>
		<p
			v-if="auth.user?.two_factor_setup_required"
			class="warn"
			role="status"
		>
			{{ t('security.required') }}
		</p>

		<section
			class="panel"
			aria-labelledby="double-authentification-titre"
		>
			<h3
				id="double-authentification-titre"
				class="panel-title"
			>
				{{ t('auth.twoFactorHeading') }}
			</h3>

			<template v-if="recoveryCodes">
				<h4>{{ t('security.recoveryHeading') }}</h4>
				<p>{{ t('security.recoveryIntro') }}</p>
				<ul data-testid="recovery-codes">
					<li
						v-for="recovery in recoveryCodes"
						:key="recovery"
					>
						<code>{{ recovery }}</code>
					</li>
				</ul>
				<button
					type="button"
					@click="recoveryCodes = null"
				>
					<ActionIcon name="check" />{{ t('security.done') }}
				</button>
			</template>

			<template v-else-if="auth.user?.two_factor_enabled">
				<p>{{ t('security.enabled') }}</p>
				<div
					v-if="action === null"
					class="toolbar"
				>
					<button
						type="button"
						class="quiet"
						@click="action = 'regenerate'"
					>
						<ActionIcon name="refresh" />{{ t('security.openRegenerate') }}
					</button>
					<button
						type="button"
						class="quiet"
						@click="action = 'disable'"
					>
						<ActionIcon name="cancel" />{{ t('security.openDisable') }}
					</button>
				</div>
				<form
					v-else
					v-focus-first
					@submit.prevent="submitAction"
				>
					<label for="security-code">{{ t('security.codeForAction') }}</label>
					<input
						id="security-code"
						v-model="code"
						inputmode="numeric"
						autocomplete="one-time-code"
					>
					<p
						v-if="error"
						role="alert"
					>
						{{ error }}
					</p>
					<div class="form-actions">
						<button
							type="submit"
							:class="{ danger: action === 'disable' }"
							:disabled="busy || !code"
						>
							<ActionIcon
								:name="action === 'disable' ? 'cancel' : 'refresh'"
								:busy="busy"
							/>{{ t(action === 'disable' ? 'security.disable' : 'security.regenerate') }}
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
			</template>

			<template v-else>
				<p>{{ t('security.disabled') }}</p>
				<button
					v-if="!enrollment"
					type="button"
					:disabled="busy"
					@click="start"
				>
					<ActionIcon
						name="twoFactor"
						:busy="busy"
					/>{{ t('security.enable') }}
				</button>
				<form
					v-else
					v-focus-first
					@submit.prevent="confirm"
				>
					<p>{{ t('security.scan') }}</p>
					<canvas
						ref="canvas"
						role="img"
						:aria-label="t('security.qrLabel')"
					/>
					<p>
						{{ t('security.secretLabel') }}
						<code data-testid="totp-secret">{{ enrollment.secret }}</code>
					</p>
					<label for="security-confirm">{{ t('security.confirmCode') }}</label>
					<input
						id="security-confirm"
						v-model="code"
						inputmode="numeric"
						autocomplete="one-time-code"
						required
					>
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
								name="check"
								:busy="busy"
							/>{{ t('security.confirm') }}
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
			</template>

			<p
				v-if="error && enrollment === null && action === null"
				role="alert"
			>
				{{ error }}
			</p>
		</section>

		<VaultPanel />
		<PasswordChangeForm />
	</section>
</template>

<style scoped>
/* Un cadre par sujet, espacés comme les blocs des autres écrans. */
.security > * + * {
	margin-block-start: 1lh;
}
</style>
