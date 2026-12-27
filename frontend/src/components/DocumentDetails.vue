<!--
	Détails d'un document de la GED (ged-chiffree-8, 11.11) : mots-clés,
	commentaires et historique des versions. Le panneau se lit d'abord ; chaque
	bouton ouvre son formulaire, un seul à la fois.

	- Mots-clés et commentaires sont stockés en clair (comme le nom et le type)
	  pour la recherche côté serveur : un avertissement, dans leurs formulaires,
	  rappelle de n'y écrire aucun secret.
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
import { vFocusFirst } from '../utils/focusFirst'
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
	/** Envoi d'une nouvelle version commencé ou terminé. */
	sending: [active: boolean]
}>()

const { t, locale } = useI18n()

const comments = ref<DocumentComment[]>([])
const versions = ref<EvidenceDocument[]>([])
/** Mots-clés enregistrés. */
const keywords = ref<string[]>([])
/** Formulaire ouvert, ou null en lecture. */
const editing = ref<'keywords' | 'comment' | 'version' | null>(null)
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

// La vue parente garde le panneau ouvert tant que l'envoi dure.
watch(() => versionSent.value !== null, (active) => emit('sending', active), { flush: 'sync' })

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

/** Referme le formulaire ouvert et oublie la saisie. */
function closeForm(): void {
	editing.value = null
	keywordsText.value = keywords.value.join(', ')
	newComment.value = ''
	versionFile.value = null
	versionCheck.value = null
	versionConfirm.value = false
	error.value = null
}

/**
 * Ouvre un formulaire, à la place de celui qui serait ouvert.
 *
 * @param form Formulaire à ouvrir.
 */
function openForm(form: 'keywords' | 'comment' | 'version'): void {
	closeForm()
	message.value = null
	editing.value = form
}

/**
 * Charge les commentaires et l'historique du document.
 *
 * @param document Version courante.
 */
async function load(document: EvidenceDocument): Promise<void> {
	keywords.value = document.keywords
	closeForm()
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
		const entered = keywordsText.value.split(',').map((keyword) => keyword.trim()).filter((keyword) => keyword !== '')
		keywords.value = await saveKeywords(props.document.id, entered)
		closeForm()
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
		closeForm()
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
	const input = event.target as HTMLInputElement
	const chosen = input.files?.[0] ?? null
	versionFile.value = null
	versionCheck.value = null
	versionConfirm.value = false
	error.value = null
	message.value = null
	if (chosen === null || props.policy === null) {
		return
	}
	const check = await checkFile(chosen, props.policy)
	// Formulaire refermé pendant le contrôle : le fichier est oublié, mais un refus reste signalé.
	const abandoned = versionInput.value !== input
	if (check.rejection !== null) {
		if (!abandoned) {
			error.value = t(`documents.rejections.${check.rejection}`, {
				name: chosen.name,
				type: check.type,
				max: formatSize(props.policy.max_file_size, locale.value),
			})
			input.value = ''
		}
		await reportRejection(props.testId, chosen, check.type, check.rejection).catch(() => null)
		return
	}
	if (!abandoned) {
		versionFile.value = chosen
		versionCheck.value = check
	}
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
		closeForm()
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
			tabindex="-1"
		>
			{{ t('documents.details.heading', { name: document.name }) }}
		</h3>
		<p
			v-if="error && editing === null"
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

		<div class="toolbar">
			<h4>{{ t('documents.details.keywords') }}</h4>
			<button
				v-if="editing !== 'keywords'"
				type="button"
				class="quiet"
				:disabled="versionSent !== null"
				@click="openForm('keywords')"
			>
				<ActionIcon name="edit" />{{ t('documents.details.editKeywords') }}
			</button>
		</div>
		<form
			v-if="editing === 'keywords'"
			v-focus-first
			@submit.prevent="storeKeywords"
		>
			<p
				id="details-avertissement"
				class="warn"
			>
				<NfIcon name="warning" />{{ t('documents.details.clearWarning') }}
			</p>
			<label for="details-mots-cles">{{ t('documents.details.keywords') }}</label>
			<input
				id="details-mots-cles"
				v-model="keywordsText"
				type="text"
				maxlength="900"
				aria-describedby="details-avertissement details-mots-cles-aide"
			>
			<small id="details-mots-cles-aide">{{ t('documents.details.keywordsHelp') }}</small>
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
					/>{{ t('documents.details.saveKeywords') }}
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
		<p v-else-if="keywords.length === 0">
			{{ t('documents.details.noKeywords') }}
		</p>
		<p
			v-else
			class="keywords"
		>
			<span
				v-for="keyword in keywords"
				:key="keyword"
				class="tag tag-outline"
			>{{ keyword }}</span>
		</p>

		<div class="toolbar">
			<h4>{{ t('documents.details.comments') }}</h4>
			<button
				v-if="editing !== 'comment'"
				type="button"
				class="quiet"
				:disabled="versionSent !== null"
				@click="openForm('comment')"
			>
				<ActionIcon name="create" />{{ t('documents.details.openComment') }}
			</button>
		</div>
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
				<button
					v-if="entry.can_delete"
					type="button"
					class="link-button"
					:disabled="busy"
					:aria-label="t('comments.deleteOf', { author: entry.author ?? t('documents.unknownOwner'), date: formatDateTime(entry.created_at, locale) ?? '' })"
					@click="removeComment(entry)"
				>
					{{ t('documents.details.deleteComment') }}
				</button>
				<p class="comment-body">
					{{ entry.body }}
				</p>
			</li>
		</ul>
		<form
			v-if="editing === 'comment'"
			v-focus-first
			@submit.prevent="comment"
		>
			<p
				id="details-avertissement"
				class="warn"
			>
				<NfIcon name="warning" />{{ t('documents.details.clearWarning') }}
			</p>
			<label for="details-commentaire">{{ t('documents.details.newComment') }}</label>
			<textarea
				id="details-commentaire"
				v-model="newComment"
				maxlength="2000"
				rows="3"
				aria-describedby="details-avertissement"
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
					:disabled="busy || newComment.trim() === ''"
				>
					<ActionIcon
						name="create"
						:busy="busy"
					/>{{ t('documents.details.addComment') }}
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

		<div class="toolbar">
			<h4>{{ t('documents.details.versions') }}</h4>
			<button
				v-if="document.has_key && editing !== 'version'"
				type="button"
				class="quiet"
				@click="openForm('version')"
			>
				<ActionIcon name="create" />{{ t('documents.details.openVersion') }}
			</button>
			<small v-else-if="!document.has_key">{{ t('documents.details.versionNeedsKey') }}</small>
		</div>
		<form
			v-if="editing === 'version'"
			v-focus-first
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
			<div
				v-if="versionCheck?.executable"
				class="checks"
			>
				<label>
					<input
						v-model="versionConfirm"
						type="checkbox"
					>
					{{ t('documents.malicious.confirm') }}
				</label>
			</div>
			<progress
				v-if="versionSent !== null"
				max="100"
				:value="versionProgress"
				:aria-label="t('documents.progress')"
			>
				{{ versionProgress }} %
			</progress>
			<p
				v-if="error"
				role="alert"
			>
				{{ error }}
			</p>
			<div class="form-actions">
				<button
					type="submit"
					:disabled="versionFile === null || versionSent !== null || awaitingConfirmation"
				>
					<ActionIcon
						name="create"
						:busy="versionSent !== null"
					/>{{ t('documents.details.uploadVersion') }}
				</button>
				<button
					type="button"
					class="quiet"
					:disabled="versionSent !== null"
					@click="closeForm"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>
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

		<button
			type="button"
			class="quiet details-close"
			:disabled="versionSent !== null"
			@click="emit('close')"
		>
			<ActionIcon name="cancel" />{{ t('documents.details.close') }}
		</button>
	</section>
</template>

<style scoped>
/* Titre de chaque partie et son action sur une ligne, détachés de la partie précédente. */
.toolbar {
	min-height: 1.7lh;
}

:is(p, ul, form) + .toolbar,
.details-close {
	margin-block-start: 0.5lh;
}

.keywords {
	display: flex;
	flex-wrap: wrap;
	gap: 0.3lh 1ch;
}

/* Vue retire les blancs entre deux éléments : l'action se détache ici de la date. */
li .link-button {
	margin-inline-start: 1ch;
}

.comment-body {
	white-space: pre-wrap;
}
</style>
