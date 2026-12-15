<!--
	Détails d'un document de la GED (ged-chiffree-8, 11.11) : mots-clés,
	commentaires et historique des versions.

	- Mots-clés et commentaires sont stockés en clair (comme le nom et le type)
	  pour la recherche côté serveur : un avertissement rappelle de n'y écrire
	  aucun secret.
	- Une nouvelle version est un nouveau dépôt chiffré dans le navigateur pour
	  les détenteurs de la version courante ; elle reprend les liens et les
	  accès. Les anciennes versions restent lisibles par leurs détenteurs.
	- Le panneau s'ouvre sur la version courante ; ouvrir une version passe par
	  la vue parente (même aperçu que la liste).
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	addComment,
	deleteComment,
	fetchComments,
	fetchVersions,
	NoTeamKeyError,
	reportRejection,
	saveKeywords,
	uploadVersion,
	type DocumentComment,
	type EvidenceDocument,
} from '../api/documents'
import { formatDateTime } from '../utils/dates'
import { checkFile, type FileCheck, type UploadPolicy } from '../utils/fileCheck'
import { formatSize } from '../utils/sizes'
import ActionIcon from './ActionIcon.vue'
import NfIcon from './NfIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Version courante du document. */
	document: EvidenceDocument
	/** Politique de dépôt (contrôle du fichier d'une nouvelle version). */
	policy: UploadPolicy | null
}>()

const emit = defineEmits<{
	/** Métadonnées ou versions modifiées : la liste est à relire. */
	changed: [current?: EvidenceDocument]
	/** Ouvrir une version (aperçu de la vue parente). */
	open: [version: EvidenceDocument]
	/** Fermer le panneau. */
	close: []
}>()

const { t, locale } = useI18n()

const comments = ref<DocumentComment[]>([])
const versions = ref<EvidenceDocument[]>([])
const keywordsText = ref('')
const newComment = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/** Nouvelle version : fichier contrôlé, confirmation, octets envoyés. */
const versionFile = ref<File | null>(null)
const versionCheck = ref<FileCheck | null>(null)
const versionConfirm = ref(false)
const versionSent = ref<number | null>(null)
const versionInput = ref<HTMLInputElement | null>(null)

/**
 * Message d'une erreur de l'API.
 *
 * @param caught Erreur levée.
 * @returns Le message à afficher.
 */
function failure(caught: unknown): string {
	if (caught instanceof NoTeamKeyError) {
		return t('documents.noTeamKey')
	}
	if (caught instanceof ApiError && caught.status === 409) {
		return t('documents.details.versionConflict')
	}
	if (caught instanceof ApiError && caught.status === 422) {
		return caught.firstMessage()
	}

	return t('auth.unexpected')
}

/**
 * Charge les commentaires et l'historique du document.
 *
 * @param document Version courante.
 */
async function load(document: EvidenceDocument): Promise<void> {
	error.value = null
	keywordsText.value = document.keywords.join(', ')
	try {
		const [receivedComments, receivedVersions] = await Promise.all([fetchComments(document.id), fetchVersions(document.id)])
		if (document.id === props.document.id) {
			comments.value = receivedComments
			versions.value = receivedVersions
		}
	} catch (caught) {
		error.value = failure(caught)
	}
}

/** Enregistre les mots-clés saisis, séparés par des virgules. */
async function storeKeywords(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		const keywords = keywordsText.value.split(',').map((keyword) => keyword.trim()).filter((keyword) => keyword !== '')
		const saved = await saveKeywords(props.document.id, keywords)
		keywordsText.value = saved.join(', ')
		message.value = t('common.saved')
		emit('changed')
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/** Ajoute le commentaire saisi. */
async function comment(): Promise<void> {
	if (newComment.value.trim() === '') {
		return
	}
	busy.value = true
	error.value = null
	message.value = null
	try {
		comments.value.push(await addComment(props.document.id, newComment.value.trim()))
		newComment.value = ''
		emit('changed')
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/**
 * Retire un commentaire après confirmation.
 *
 * @param entry Commentaire à retirer.
 */
async function removeComment(entry: DocumentComment): Promise<void> {
	if (!globalThis.confirm(t('documents.details.confirmDeleteComment'))) {
		return
	}
	busy.value = true
	error.value = null
	try {
		await deleteComment(entry.id)
		comments.value = comments.value.filter((other) => other.id !== entry.id)
		emit('changed')
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		busy.value = false
	}
}

/**
 * Contrôle le fichier choisi pour une nouvelle version (13.08).
 *
 * @param event Changement du champ de fichier.
 */
async function chooseVersion(event: Event): Promise<void> {
	const chosen = (event.target as HTMLInputElement).files?.[0] ?? null
	versionFile.value = null
	versionCheck.value = null
	versionConfirm.value = false
	error.value = null
	message.value = null
	if (chosen === null || props.policy === null) {
		return
	}
	const check = await checkFile(chosen, props.policy)
	if (check.rejection !== null) {
		error.value = t(`documents.rejections.${check.rejection}`, {
			name: chosen.name,
			type: check.type,
			max: formatSize(props.policy.max_file_size, locale.value),
		})
		if (versionInput.value) {
			versionInput.value.value = ''
		}
		await reportRejection(props.testId, chosen, check.type, check.rejection).catch(() => null)
		return
	}
	versionFile.value = chosen
	versionCheck.value = check
}

/** Vrai si la nouvelle version attend la confirmation d'un contenu potentiellement malveillant. */
const awaitingConfirmation = computed(() => versionCheck.value?.executable === true && !versionConfirm.value)

/** Avancement de l'envoi de la nouvelle version, en pour cent. */
const versionProgress = computed(() => {
	const size = versionFile.value?.size ?? 0

	return size === 0 || versionSent.value === null ? 0 : Math.min(100, Math.round((versionSent.value / size) * 100))
})

/** Chiffre et dépose la nouvelle version, puis recharge l'historique. */
async function sendVersion(): Promise<void> {
	const chosen = versionFile.value
	const check = versionCheck.value
	if (chosen === null || check === null || awaitingConfirmation.value) {
		return
	}
	versionSent.value = 0
	error.value = null
	message.value = null
	try {
		const current = await uploadVersion(props.document.id, chosen, check, versionConfirm.value, (bytes) => {
			versionSent.value = bytes
		})
		versionFile.value = null
		versionCheck.value = null
		if (versionInput.value) {
			versionInput.value.value = ''
		}
		message.value = t('documents.details.versionUploaded', { version: current.version })
		emit('changed', current)
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		versionSent.value = null
	}
}

watch(() => props.document, (document) => {
	void load(document)
}, { immediate: true })
</script>

<template>
	<section
		class="panel"
		aria-labelledby="details-titre"
	>
		<h3
			id="details-titre"
			class="panel-title"
		>
			{{ t('documents.details.heading', { name: document.name }) }}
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
		<p class="tag tag-yellow">
			<NfIcon name="warning" />{{ t('documents.details.clearWarning') }}
		</p>

		<form @submit.prevent="storeKeywords">
			<label for="details-mots-cles">{{ t('documents.details.keywords') }}</label>
			<input
				id="details-mots-cles"
				v-model="keywordsText"
				type="text"
				maxlength="900"
				:aria-describedby="'details-mots-cles-aide'"
			>
			<small id="details-mots-cles-aide">{{ t('documents.details.keywordsHelp') }}</small>
			<button
				type="submit"
				:disabled="busy"
			>
				<ActionIcon name="save" />{{ t('documents.details.saveKeywords') }}
			</button>
		</form>

		<h4>{{ t('documents.details.comments') }}</h4>
		<p v-if="comments.length === 0">
			{{ t('documents.details.noComments') }}
		</p>
		<ul v-else>
			<li
				v-for="entry in comments"
				:key="entry.id"
			>
				<strong>{{ entry.author ?? t('documents.unknownOwner') }}</strong>
				<small> · {{ formatDateTime(entry.created_at, locale) }}</small>
				<p class="comment-body">
					{{ entry.body }}
				</p>
				<button
					v-if="entry.can_delete"
					type="button"
					class="link-button"
					:disabled="busy"
					@click="removeComment(entry)"
				>
					{{ t('documents.details.deleteComment') }}
				</button>
			</li>
		</ul>
		<form @submit.prevent="comment">
			<label for="details-commentaire">{{ t('documents.details.newComment') }}</label>
			<textarea
				id="details-commentaire"
				v-model="newComment"
				maxlength="2000"
				rows="3"
			/>
			<button
				type="submit"
				:disabled="busy || newComment.trim() === ''"
			>
				<ActionIcon name="create" />{{ t('documents.details.addComment') }}
			</button>
		</form>

		<h4>{{ t('documents.details.versions') }}</h4>
		<table>
			<caption class="visually-hidden">
				{{ t('documents.details.versionsCaption', { name: document.name }) }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('documents.details.version') }}
					</th>
					<th scope="col">
						{{ t('documents.name') }}
					</th>
					<th scope="col">
						{{ t('documents.size') }}
					</th>
					<th scope="col">
						{{ t('documents.details.uploadedAt') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="version in versions"
					:key="version.id"
				>
					<td>
						{{ t('documents.details.versionNumber', { version: version.version }) }}
						<span
							v-if="!version.superseded"
							class="tag tag-green"
						>{{ t('documents.details.current') }}</span>
					</td>
					<td>
						<button
							v-if="version.has_key"
							type="button"
							class="link-button"
							@click="emit('open', version)"
						>
							{{ version.name }}
						</button>
						<template v-else>
							{{ version.name }}
						</template>
					</td>
					<td>{{ formatSize(version.plain_size, locale) }}</td>
					<td>{{ formatDateTime(version.created_at, locale) }}</td>
				</tr>
			</tbody>
		</table>

		<form
			v-if="document.has_key"
			@submit.prevent="sendVersion"
		>
			<label for="details-version">{{ t('documents.details.newVersion') }}</label>
			<input
				id="details-version"
				ref="versionInput"
				type="file"
				:disabled="versionSent !== null"
				@change="chooseVersion"
			>
			<label v-if="versionCheck?.executable">
				<input
					v-model="versionConfirm"
					type="checkbox"
				>
				{{ t('documents.malicious.confirm') }}
			</label>
			<button
				type="submit"
				:disabled="versionFile === null || versionSent !== null || awaitingConfirmation"
			>
				<ActionIcon name="create" />{{ t('documents.details.uploadVersion') }}
			</button>
			<progress
				v-if="versionSent !== null"
				max="100"
				:value="versionProgress"
			>
				{{ versionProgress }} %
			</progress>
		</form>
		<p v-else>
			<small>{{ t('documents.details.versionNeedsKey') }}</small>
		</p>
		<button
			type="button"
			@click="emit('close')"
		>
			<ActionIcon name="cancel" />{{ t('documents.details.close') }}
		</button>
	</section>
</template>

<style scoped>
.comment-body {
	white-space: pre-wrap;
}
</style>
