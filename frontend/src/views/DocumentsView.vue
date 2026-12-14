<!--
	Documents d'un test (ged-chiffree-3, 11.11, maquette 11 de 15.01) : dépôt
	d'une preuve chiffrée dans le navigateur pour l'équipe du test, puis liste
	des documents avec leurs liens et leur accès.

	Le fichier est chiffré dans un Worker (13.04) et envoyé par parties de
	16 Mio pendant le chiffrement (13.01) ; il n'est visible qu'une fois que le
	serveur a vérifié la taille et le hash du blob. L'accès combine ACL et
	trousseau (11.11) : « Lisible » si l'utilisateur détient une entrée du
	trousseau, « Partage demandé » sinon.

	Ouvrir un document lisible (ged-chiffree-4) le déchiffre dans le Worker de
	session après contrôle du hash du blob ; l'aperçu suit 13.04 (images PNG,
	JPEG, WebP, GIF reconnues à leur signature, texte en textContent) ; tout
	document se télécharge en application/octet-stream. Le partage viendra avec
	ged-chiffree-5.
-->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, getJson } from '../api/client'
import { fetchDocuments, NoDocumentKeyError, NoTeamKeyError, openEvidence, saveEvidence, uploadEvidence, type DocumentLink, type EvidenceDocument } from '../api/documents'
import { TEST_CONTEXT } from '../api/testContext'
import type { Vulnerability } from '../api/vulnerabilities'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import NfIcon from '../components/NfIcon.vue'
import { CryptoError } from '../crypto'
import { previewOf, type EvidencePreview } from '../utils/evidencePreview'
import { formatSize } from '../utils/sizes'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t, locale } = useI18n()
/** Contexte du gabarit : test chargé (phases). */
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

const documents = ref<EvidenceDocument[]>([])
const vulnerabilities = ref<Vulnerability[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/** Fichier choisi et liens retenus (le test entier par défaut). */
const file = ref<File | null>(null)
const selectedLinks = ref<string[]>([])
/** Octets chiffrés envoyés pendant le dépôt, ou null hors dépôt. */
const sent = ref<number | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)

/**
 * Clé d'option d'un lien (« type:id »).
 *
 * @param link Lien vers un objet du test.
 * @returns La clé.
 */
function linkKey(link: DocumentLink): string {
	return `${link.type}:${link.id}`
}

/** Objets rattachables : le test entier, ses phases, ses vulnérabilités. */
const linkOptions = computed(() => {
	const current = test.value
	if (current === null) {
		return []
	}

	return [
		{ key: linkKey({ type: 'test', id: current.id }), short: t('documents.wholeTest'), label: t('documents.wholeTest') },
		...current.phases.map((phase) => {
			const label = t('documents.phase', { phase: t(`tests.phaseNames.${phase.code}`) })
			return { key: linkKey({ type: 'phase', id: phase.id }), short: label, label }
		}),
		...vulnerabilities.value.map((vulnerability) => ({
			key: linkKey({ type: 'vulnerability', id: vulnerability.id }),
			short: vulnerability.reference,
			label: `${vulnerability.reference} — ${vulnerability.title}`,
		})),
	]
})

/** Libellé court de chaque lien, pour la liste. */
const linkLabels = computed(() => new Map(linkOptions.value.map((option) => [option.key, option.short])))

/**
 * Libellés des liens d'un document.
 *
 * @param document Document de la liste.
 * @returns Les libellés, séparés par des virgules.
 */
function linksOf(document: EvidenceDocument): string {
	return document.links.map((link) => linkLabels.value.get(linkKey(link)) ?? link.type).join(', ')
}

/**
 * Charge les documents et les vulnérabilités du test (cibles des liens).
 *
 * @param id Identifiant du test.
 */
async function load(id: string): Promise<void> {
	loading.value = true
	error.value = null
	try {
		const received = await fetchDocuments(id)
		const all: Vulnerability[] = []
		for (let page = 1, last = 1; page <= last; page++) {
			const response = await getJson<{ data: Vulnerability[], meta: { last_page: number } }>(
				`/tests/${encodeURIComponent(id)}/vulnerabilities?page=${page}&sort=reference&order=asc`,
			)
			all.push(...response.data)
			last = response.meta.last_page
		}
		if (id === props.id) {
			documents.value = received
			vulnerabilities.value = all
			selectedLinks.value = [linkKey({ type: 'test', id })]
		}
	} catch (caught) {
		if (id === props.id) {
			error.value = caught instanceof ApiError && caught.status === 403 ? t('documents.forbidden') : t('auth.unexpected')
		}
	} finally {
		if (id === props.id) {
			loading.value = false
		}
	}
}

/**
 * Retient le fichier choisi.
 *
 * @param event Changement du champ de fichier.
 */
function choose(event: Event): void {
	file.value = (event.target as HTMLInputElement).files?.[0] ?? null
	message.value = null
}

/**
 * Message d'erreur d'un dépôt refusé ou interrompu.
 *
 * @param caught Erreur levée par le dépôt.
 * @returns Le message à afficher.
 */
function failureMessage(caught: unknown): string {
	if (caught instanceof NoTeamKeyError) {
		return t('documents.noTeamKey')
	}
	if (caught instanceof ApiError && caught.status === 422) {
		return Object.values(caught.details).flat()[0] ?? caught.message
	}
	if (caught instanceof ApiError && caught.status === 429) {
		return t('documents.busy')
	}

	return t('documents.failed')
}

/** Chiffre et dépose le fichier choisi, puis recharge la liste. */
async function upload(): Promise<void> {
	const chosen = file.value
	if (chosen === null || selectedLinks.value.length === 0 || sent.value !== null) {
		return
	}
	error.value = null
	message.value = null
	sent.value = 0
	const links = selectedLinks.value.map((key): DocumentLink => {
		const [type, id] = key.split(':') as [DocumentLink['type'], string]
		return { type, id }
	})
	try {
		const document = await uploadEvidence(props.id, chosen, links, (bytes) => {
			sent.value = bytes
		})
		message.value = t('documents.uploaded', { name: document.name })
		file.value = null
		if (fileInput.value) {
			fileInput.value.value = ''
		}
		documents.value = await fetchDocuments(props.id)
	} catch (caught) {
		error.value = failureMessage(caught)
	} finally {
		sent.value = null
	}
}

/** Avancement du dépôt, en pourcentage (le blob dépasse à peine le clair). */
const progress = computed(() => {
	const size = file.value?.size ?? 0
	return sent.value === null || size === 0 ? 0 : Math.min(100, Math.round(100 * sent.value / size))
})

/** Document ouvert : fiche, clair déchiffré, aperçu et URL blob: d'une image. */
interface OpenedEvidence {
	document: EvidenceDocument
	plain: Blob
	preview: EvidencePreview
	imageUrl: string | null
}

const opened = ref<OpenedEvidence | null>(null)
const opening = ref<string | null>(null)
const openError = ref<string | null>(null)

/** Ferme le document ouvert et libère l'URL de son aperçu. */
function closeEvidence(): void {
	if (opened.value?.imageUrl) {
		URL.revokeObjectURL(opened.value.imageUrl)
	}
	opened.value = null
	openError.value = null
}

/**
 * Message d'une ouverture refusée ou échouée.
 *
 * @param caught Erreur levée par le déchiffrement.
 * @returns Le message à afficher.
 */
function openFailure(caught: unknown): string {
	if (caught instanceof NoDocumentKeyError) {
		return t('documents.noKey')
	}
	if (caught instanceof CryptoError && ['locked', 'integrity', 'no_key', 'unsupported'].includes(caught.reason)) {
		return t(`documents.openErrors.${caught.reason}`)
	}

	return t('documents.openErrors.failed')
}

/**
 * Déchiffre et ouvre un document : aperçu s'il est permis (13.04).
 *
 * @param document Document de la liste.
 */
async function open(document: EvidenceDocument): Promise<void> {
	closeEvidence()
	opening.value = document.id
	try {
		const { plain } = await openEvidence(document.id)
		const preview = await previewOf(plain, document.mime)
		// L'image affichée porte le type reconnu à sa signature, jamais le type déclaré.
		const imageUrl = preview.kind === 'image' ? URL.createObjectURL(new Blob([plain], { type: preview.type })) : null
		opened.value = { document, plain, preview, imageUrl }
	} catch (caught) {
		openError.value = openFailure(caught)
	} finally {
		opening.value = null
	}
}

onBeforeUnmount(closeEvidence)

watch(() => props.id, (id) => {
	closeEvidence()
	documents.value = []
	void load(id)
}, { immediate: true })
</script>

<template>
	<section
		class="panel"
		aria-labelledby="documents-titre"
	>
		<h3
			id="documents-titre"
			class="panel-title"
		>
			{{ t('documents.heading') }}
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

		<form
			class="documents-upload"
			@submit.prevent="upload"
		>
			<label for="document-fichier">{{ t('documents.file') }}</label>
			<input
				id="document-fichier"
				ref="fileInput"
				type="file"
				:disabled="sent !== null"
				@change="choose"
			>
			<label for="document-liens">{{ t('documents.linkedTo') }}</label>
			<select
				id="document-liens"
				v-model="selectedLinks"
				multiple
				:size="Math.min(6, Math.max(2, linkOptions.length))"
				:disabled="sent !== null"
			>
				<option
					v-for="option in linkOptions"
					:key="option.key"
					:value="option.key"
				>
					{{ option.label }}
				</option>
			</select>
			<p>
				<button
					type="submit"
					:disabled="file === null || selectedLinks.length === 0 || sent !== null"
				>
					<NfIcon name="upload" />{{ t('documents.upload') }}
				</button>
				<small><NfIcon name="key" />{{ t('documents.encryptedForTeam') }}</small>
			</p>
			<p v-if="sent !== null">
				<label for="document-avancement">{{ t('documents.progress') }}</label>
				<progress
					id="document-avancement"
					max="100"
					:value="progress"
				>
					{{ progress }} %
				</progress>
			</p>
		</form>

		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<p v-else-if="documents.length === 0">
			{{ t('documents.empty') }}
		</p>
		<table v-else>
			<caption class="visually-hidden">
				{{ t('documents.caption') }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('documents.name') }}
					</th>
					<th scope="col">
						{{ t('documents.type') }}
					</th>
					<th scope="col">
						{{ t('documents.size') }}
					</th>
					<th scope="col">
						{{ t('documents.links') }}
					</th>
					<th scope="col">
						{{ t('documents.owner') }}
					</th>
					<th scope="col">
						{{ t('documents.access') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="document in documents"
					:key="document.id"
				>
					<td>
						<button
							v-if="document.has_key"
							type="button"
							class="link-button"
							:disabled="opening !== null"
							:aria-busy="opening === document.id"
							@click="open(document)"
						>
							{{ document.name }}
						</button>
						<template v-else>
							{{ document.name }}
						</template>
					</td>
					<td><code>{{ document.mime }}</code></td>
					<td>{{ formatSize(document.plain_size, locale) }}</td>
					<td>{{ linksOf(document) }}</td>
					<td>{{ document.owner ?? t('documents.unknownOwner') }}</td>
					<td>
						<span
							v-if="document.has_key"
							class="tag tag-green"
						><NfIcon name="readable" />{{ t('documents.readable') }}</span>
						<span
							v-else
							class="tag tag-yellow"
						><NfIcon name="in_progress" />{{ t('documents.shareRequested') }}</span>
					</td>
				</tr>
			</tbody>
		</table>
		<p>
			<small>{{ t('documents.previewNote') }}</small>
		</p>
	</section>

	<p
		v-if="openError"
		role="alert"
	>
		{{ openError }}
	</p>
	<LoadingThrobber
		v-if="opening !== null"
		:label="t('documents.decrypting')"
		visible-label
	/>
	<section
		v-if="opened"
		class="panel"
		aria-labelledby="document-ouvert-titre"
	>
		<h3
			id="document-ouvert-titre"
			class="panel-title"
		>
			{{ opened.document.name }}
		</h3>
		<figure v-if="opened.preview.kind === 'image' && opened.imageUrl">
			<img
				:src="opened.imageUrl"
				:alt="t('documents.imageAlt', { name: opened.document.name })"
				class="evidence-image"
			>
			<figcaption><small>{{ t('documents.decryptedInMemory') }}</small></figcaption>
		</figure>
		<template v-else-if="opened.preview.kind === 'text'">
			<pre
				class="evidence-text"
				tabindex="0"
				:aria-label="t('documents.textPreview')"
			>{{ opened.preview.text }}</pre>
			<p v-if="opened.preview.truncated">
				<small>{{ t('documents.truncated') }}</small>
			</p>
		</template>
		<p v-else>
			{{ t('documents.noPreview') }}
		</p>
		<dl class="evidence-facts">
			<dt>{{ t('documents.owner') }}</dt>
			<dd>{{ opened.document.owner ?? t('documents.unknownOwner') }}</dd>
			<dt>{{ t('documents.schema') }}</dt>
			<dd><code>{{ opened.document.schema_crypto }}</code></dd>
			<dt>{{ t('documents.fingerprint') }}</dt>
			<dd><code>{{ opened.document.cipher_hash }}</code></dd>
		</dl>
		<p>
			<button
				type="button"
				@click="saveEvidence(opened.plain, opened.document.name)"
			>
				<NfIcon name="save" />{{ t('documents.download') }}
			</button>
			<button
				type="button"
				@click="closeEvidence"
			>
				<NfIcon name="cancel" />{{ t('documents.close') }}
			</button>
		</p>
	</section>
</template>

<style scoped>
.documents-upload {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 0.5lh 1ch;
	align-items: start;
	margin-block-end: 1lh;
}

.documents-upload p {
	grid-column: 1 / -1;
	margin: 0;
}

.link-button {
	padding: 0;
	border: none;
	background: none;
	color: inherit;
	text-align: start;
	text-decoration: underline;
	cursor: pointer;
}

.evidence-image {
	max-inline-size: 100%;
	max-block-size: 60vh;
}

.evidence-text {
	max-block-size: 60vh;
	overflow: auto;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}

.evidence-facts {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 0 2ch;
}

.evidence-facts dd {
	margin: 0;
	overflow-wrap: anywhere;
}

.documents-upload p button {
	margin-inline-end: 1ch;
}
</style>
