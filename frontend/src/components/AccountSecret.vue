<!--
	Secret d'un compte de test du périmètre (engagement-7, 11.07, 13.01) : mot de
	passe ou clé, chiffré dans le navigateur pour l'équipe du test et rangé dans
	la GED comme une preuve, lié au compte. Le serveur ne voit jamais le clair.

	- « Enregistrer un secret » chiffre la saisie et la dépose ; « Remplacer »
	  dépose une nouvelle version du même document (historique de la GED). Avant
	  un premier dépôt, la liste des documents est relue : un secret déposé
	  entre-temps par un collègue est remplacé, jamais doublé.
	- Le secret est enveloppé et complété jusqu'à une taille fixe avant le
	  chiffrement (utils/accountSecret) : la taille visible ne livre pas sa
	  longueur.
	- « Afficher » déchiffre la dernière version dans le Worker de session
	  (coffre déverrouillé) ; le clair n'est affiché que comme du texte, et oublié
	  au masquage, au verrouillage du coffre et au changement de version.
-->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	fetchDocuments,
	NoDocumentKeyError,
	NoTeamKeyError,
	openEvidence,
	uploadEvidence,
	uploadVersion,
	type EvidenceDocument,
} from '../api/documents'
import type { ScopeObject } from '../api/scope'
import { CryptoError } from '../crypto'
import { useAuthStore } from '../stores/auth'
import { decodeSecret, encodeSecret } from '../utils/accountSecret'
import ActionIcon from './ActionIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Compte de test. */
	account: ScopeObject
	/** Dernière version du secret dans la GED, ou null. */
	secret: EvidenceDocument | null
	/** Vrai si l'utilisateur peut déposer un secret (équipe du test). */
	canWrite: boolean
}>()

const emit = defineEmits<{
	/** Secret déposé, ou remplacé entre-temps : la liste des documents est à relire. */
	saved: []
}>()

const { t } = useI18n()
const auth = useAuthStore()

/** Saisie du secret, vidée après le dépôt. */
const draft = ref('')
const editing = ref(false)
const busy = ref(false)
/** Clair affiché, ou null quand il est masqué. */
const revealed = ref<string | null>(null)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

// Le clair ne survit ni au verrouillage du coffre ni à une nouvelle version.
watch(() => auth.vaultUnlocked, (unlocked) => {
	if (!unlocked) {
		revealed.value = null
	}
})
watch(() => props.secret?.id, () => {
	revealed.value = null
})

/**
 * Dernière version du secret du compte dans la GED, relue à l'instant.
 *
 * @returns Le document, ou null s'il n'y en a pas.
 */
async function currentSecret(): Promise<EvidenceDocument | null> {
	const documents = await fetchDocuments(props.testId)

	return documents.find((document) => !document.superseded && document.links.some((link) => link.type === 'scope_object' && link.id === props.account.id)) ?? null
}

/**
 * Message d'une erreur de dépôt ou de lecture.
 *
 * @param caught Erreur levée.
 * @returns Le message à afficher.
 */
function failure(caught: unknown): string {
	if (caught instanceof NoTeamKeyError) {
		return t('documents.noTeamKey')
	}
	if (caught instanceof NoDocumentKeyError) {
		return t('documents.noKey')
	}
	if (caught instanceof CryptoError && ['locked', 'integrity', 'no_key', 'unsupported'].includes(caught.reason)) {
		return t(`documents.openErrors.${caught.reason}`)
	}
	if (caught instanceof ApiError && caught.status === 403) {
		return t('secrets.forbidden')
	}
	if (caught instanceof ApiError && caught.status === 409) {
		return t('secrets.conflict')
	}
	if (caught instanceof ApiError && caught.status === 422) {
		return caught.firstMessage()
	}

	return t('secrets.failed')
}

/** Chiffre la saisie pour l'équipe et la dépose (nouvelle version s'il en existe une). */
async function save(): Promise<void> {
	if (draft.value === '' || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	message.value = null
	try {
		const file = new File([encodeSecret(draft.value)], `secret-${props.account.label}.txt`, { type: 'text/plain' })
		// Texte saisi ici, jamais un fichier choisi : pas d'exécutable possible.
		const check = { type: 'text/plain', executable: false }
		// Premier dépôt : un collègue a pu en faire un depuis l'affichage de la liste.
		const existing = props.secret ?? await currentSecret()
		if (existing === null) {
			await uploadEvidence(props.testId, file, [{ type: 'scope_object', id: props.account.id }], check, false)
		} else {
			await uploadVersion(existing.id, file, check, false)
		}
		draft.value = ''
		editing.value = false
		revealed.value = null
		message.value = t('secrets.saved')
		emit('saved')
	} catch (caught) {
		error.value = failure(caught)
		// Version remplacée entre-temps : la liste est relue, la saisie gardée.
		if (caught instanceof ApiError && caught.status === 409) {
			emit('saved')
		}
	} finally {
		busy.value = false
	}
}

/** Déchiffre et affiche le secret, ou le masque s'il est affiché. */
async function toggleReveal(): Promise<void> {
	if (revealed.value !== null) {
		revealed.value = null
		return
	}
	if (props.secret === null || busy.value) {
		return
	}
	busy.value = true
	error.value = null
	message.value = null
	try {
		const { plain } = await openEvidence(props.secret.id)
		revealed.value = decodeSecret(await plain.text())
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/** Ouvre ou ferme la saisie du secret. */
function toggleEditing(): void {
	editing.value = !editing.value
	draft.value = ''
	message.value = null
}
</script>

<template>
	<div class="account-secret">
		<span v-if="secret === null && !canWrite">{{ t('secrets.none') }}</span>
		<button
			v-if="secret !== null"
			type="button"
			:disabled="busy"
			:aria-pressed="revealed !== null"
			@click="toggleReveal"
		>
			<ActionIcon
				name="preview"
				:busy="busy && !editing"
			/>{{ revealed === null ? t('secrets.show') : t('secrets.hide') }}
			<span class="visually-hidden">{{ t('secrets.of', { label: account.label }) }}</span>
		</button>
		<button
			v-if="canWrite"
			type="button"
			:disabled="busy"
			:aria-expanded="editing"
			@click="toggleEditing"
		>
			<ActionIcon name="key" />{{ secret === null ? t('secrets.set') : t('secrets.replace') }}
			<span class="visually-hidden">{{ t('secrets.of', { label: account.label }) }}</span>
		</button>
		<code
			v-if="revealed !== null"
			class="secret-value"
		>{{ revealed }}</code>
		<form
			v-if="editing"
			class="secret-form"
			@submit.prevent="save"
		>
			<label :for="`secret-${account.id}`">{{ t('secrets.label', { label: account.label }) }}</label>
			<input
				:id="`secret-${account.id}`"
				v-model="draft"
				type="password"
				autocomplete="new-password"
				required
				maxlength="10000"
			>
			<button
				type="submit"
				:disabled="busy || draft === ''"
			>
				<ActionIcon
					name="save"
					:busy="busy"
				/>{{ t('secrets.encrypt') }}
			</button>
		</form>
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
	</div>
</template>
