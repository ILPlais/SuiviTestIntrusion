<!--
	Documents d'un test (ged-chiffree-3, 11.11, maquette 11 de 15.01) : dépôt
	d'une preuve chiffrée dans le navigateur pour l'équipe du test, puis liste
	des documents avec leurs liens et leur accès.

	Le fichier est chiffré dans un Worker (13.04) et envoyé par parties de
	16 Mio pendant le chiffrement (13.01) ; il n'est visible qu'une fois que le
	serveur a vérifié la taille et le hash du blob. L'accès combine ACL et
	trousseau (11.11) : « Lisible » si l'utilisateur détient une entrée du
	trousseau, « Partage demandé » sinon. Le téléchargement, l'aperçu et le
	partage viendront avec ged-chiffree-4 et ged-chiffree-5.
-->
<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, getJson } from '../api/client'
import { fetchDocuments, NoTeamKeyError, uploadEvidence, type DocumentLink, type EvidenceDocument } from '../api/documents'
import { TEST_CONTEXT } from '../api/testContext'
import type { Vulnerability } from '../api/vulnerabilities'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import NfIcon from '../components/NfIcon.vue'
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

watch(() => props.id, (id) => {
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
					<td>{{ document.name }}</td>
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

.documents-upload p button {
	margin-inline-end: 1ch;
}
</style>
