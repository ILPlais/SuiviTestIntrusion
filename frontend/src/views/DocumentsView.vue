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
	document se télécharge en application/octet-stream.

	Partage (ged-chiffree-5, décisions du 2026-12-14) : le chef de projet ouvre
	un document à un compte de l'organisation ; l'encadré « Partages à
	traiter » montre aux détenteurs chaque bénéficiaire et l'empreinte de sa
	clé, à vérifier hors bande avant de cliquer sur « Partager ». Un membre
	affecté plus tard reçoit tout le test en une seule confirmation.

	Révocation (ged-chiffree-6) : forte par défaut (nouvelle clé, document
	rechiffré dans le navigateur du révocateur) ; la révocation douce n'est
	proposée qu'avec un avertissement explicite.

	Contrôle des fichiers (ged-chiffree-7, 13.08) : au choix du fichier, le
	navigateur reconnaît son vrai type, repère les exécutables et vérifie la
	taille, avant tout chiffrement ; un refus est expliqué et signalé au serveur
	pour l'audit. Si l'organisation accepte les exécutables, l'auteur confirme
	le dépôt et le document porte l'étiquette « Contenu potentiellement
	malveillant », sans aperçu.

	Départ d'un utilisateur (ged-chiffree-9) : l'encadré « Rechiffrements à
	traiter » liste les documents à rechiffrer par l'utilisateur (un échec se
	relance) ; la direction du test voit l'avancement et les documents à
	détenteur unique, transfère la propriété d'un document à un autre détenteur
	et peut le purger depuis son panneau d'accès.
-->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, getJson } from '../api/client'
import {
	fetchDocumentAccess,
	fetchDocumentList,
	fetchShareRequests,
	grantDocumentAccess,
	groupFingerprint,
	NoDocumentKeyError,
	NoTeamKeyError,
	openEvidence,
	RekeyFailedError,
	reportRejection,
	revokeAccess,
	saveEvidence,
	serveShareRequest,
	uploadEvidence,
	type DocumentAccessList,
	type DocumentLink,
	type EvidenceDocument,
	type RevocationMode,
	type ShareRequest,
} from '../api/documents'
import { phaseLabel } from '../api/tasks'
import { TEST_CONTEXT } from '../api/testContext'
import type { Vulnerability } from '../api/vulnerabilities'
import { purgeDocument, transferOwnership } from '../api/departures'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import ReencryptionPanel from '../components/ReencryptionPanel.vue'
import DocumentDetails from '../components/DocumentDetails.vue'
import NfIcon from '../components/NfIcon.vue'
import { CryptoError } from '../crypto'
import { formatDateTime } from '../utils/dates'
import { previewOf, type EvidencePreview } from '../utils/evidencePreview'
import { checkFile, type FileCheck, type UploadPolicy } from '../utils/fileCheck'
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
/** Politique de dépôt (13.08) et contrôle du fichier choisi. */
const policy = ref<UploadPolicy | null>(null)
const fileCheck = ref<FileCheck | null>(null)
/** Confirmation de l'auteur pour un exécutable ou une charge. */
const confirmMalicious = ref(false)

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
			const label = t('documents.phase', { phase: phaseLabel(phase, t) })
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
	// Le secret d'un compte (engagement-7) se lie au compte, absent des cibles proposées ici.
	return document.links.map((link) => linkLabels.value.get(linkKey(link)) ?? (link.type === 'scope_object' ? t('documents.accountSecret') : link.type === 'tool_execution' ? t('documents.executionContent') : link.type)).join(', ')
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
		const { documents: received, policy: uploadPolicy, retentionUntil: until } = await fetchDocumentList(id, search.value)
		const requests = await fetchShareRequests(id)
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
			policy.value = uploadPolicy
			retentionUntil.value = until
			shares.value = requests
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
async function choose(event: Event): Promise<void> {
	const chosen = (event.target as HTMLInputElement).files?.[0] ?? null
	file.value = null
	fileCheck.value = null
	confirmMalicious.value = false
	message.value = null
	error.value = null
	if (chosen === null || policy.value === null) {
		return
	}
	// Contrôle avant tout chiffrement (13.08) : vrai type, exécutable, taille.
	const check = await checkFile(chosen, policy.value)
	if (check.rejection !== null) {
		error.value = t(`documents.rejections.${check.rejection}`, {
			name: chosen.name,
			type: check.type,
			max: formatSize(policy.value.max_file_size, locale.value),
		})
		if (fileInput.value) {
			fileInput.value.value = ''
		}
		// Signalé pour l'audit ; un échec du signalement ne change rien au refus.
		await reportRejection(props.id, chosen, check.type, check.rejection).catch(() => null)
		return
	}
	file.value = chosen
	fileCheck.value = check
}

/** Vrai si le dépôt attend encore la confirmation d'un contenu potentiellement malveillant. */
const awaitingConfirmation = computed(() => fileCheck.value?.executable === true && !confirmMalicious.value)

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
	const check = fileCheck.value
	if (chosen === null || check === null || awaitingConfirmation.value || selectedLinks.value.length === 0 || sent.value !== null) {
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
		const document = await uploadEvidence(props.id, chosen, links, check, confirmMalicious.value, (bytes) => {
			sent.value = bytes
		})
		message.value = t('documents.uploaded', { name: document.name })
		file.value = null
		fileCheck.value = null
		confirmMalicious.value = false
		if (fileInput.value) {
			fileInput.value.value = ''
		}
		await refreshDocuments()
		// Un nouveau document peut n'avoir qu'un détenteur (équipe sans autre clé).
		await reencryptions.value?.reload()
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
		// Jamais d'aperçu pour un contenu potentiellement malveillant (13.08).
		const preview: EvidencePreview = document.potentially_malicious ? { kind: 'none' } : await previewOf(plain, document.mime)
		// L'image affichée porte le type reconnu à sa signature, jamais le type déclaré.
		const imageUrl = preview.kind === 'image' ? URL.createObjectURL(new Blob([plain], { type: preview.type })) : null
		opened.value = { document, plain, preview, imageUrl }
	} catch (caught) {
		openError.value = openFailure(caught)
	} finally {
		opening.value = null
	}
}

/** Demandes de partage que l'utilisateur peut servir (ged-chiffree-5). */
const shares = ref<ShareRequest[]>([])
/** Demande en cours de partage, ou null. */
const sharing = ref<string | null>(null)

/**
 * Message d'un partage refusé ou échoué.
 *
 * @param caught Erreur levée par le partage.
 * @returns Le message à afficher.
 */
function shareFailure(caught: unknown): string {
	if (caught instanceof CryptoError && ['locked', 'fingerprint_mismatch', 'no_key', 'unsupported'].includes(caught.reason)) {
		return t(`documents.shares.errors.${caught.reason}`)
	}
	if (caught instanceof ApiError && caught.status === 422) {
		return Object.values(caught.details).flat()[0] ?? caught.message
	}

	return t('documents.shares.errors.failed')
}

/**
 * Sert une demande confirmée par le détenteur : son Worker chiffre les CEK
 * pour le bénéficiaire, puis la liste et le compteur du menu sont rafraîchis.
 *
 * @param request Demande à servir.
 */
async function serve(request: ShareRequest): Promise<void> {
	if (sharing.value !== null) {
		return
	}
	sharing.value = request.id
	error.value = null
	message.value = null
	try {
		await serveShareRequest(request)
		message.value = t('documents.shares.done', { name: request.beneficiary.name })
		shares.value = await fetchShareRequests(props.id)
		await reencryptions.value?.reload()
	} catch (caught) {
		error.value = shareFailure(caught)
	} finally {
		sharing.value = null
		await context?.refreshShares()
	}
}

/** Vrai si l'utilisateur gère le test (chef de projet, administrateur). */
const canManage = computed(() => test.value?.can_manage === true)
/** Document dont l'accès est affiché, avec ses ACL. */
const access = ref<{ document: EvidenceDocument, list: DocumentAccessList } | null>(null)
const grantee = ref<number | null>(null)
const granting = ref(false)

/**
 * Affiche les accès d'un document et les comptes auxquels l'ouvrir.
 *
 * @param document Document de la liste.
 */
async function showAccess(document: EvidenceDocument): Promise<void> {
	error.value = null
	try {
		access.value = { document, list: await fetchDocumentAccess(document.id) }
		grantee.value = access.value.list.candidates[0]?.user_id ?? null
		newOwner.value = ownerCandidates.value[0]?.user_id ?? null
	} catch {
		access.value = null
		error.value = t('auth.unexpected')
	}
}

/** Ouvre le document au compte choisi : une demande de partage part aux détenteurs. */
async function grant(): Promise<void> {
	const current = access.value
	if (current === null || grantee.value === null || granting.value) {
		return
	}
	granting.value = true
	error.value = null
	try {
		const granted = await grantDocumentAccess(current.document.id, grantee.value)
		message.value = t('documents.shares.granted', { name: granted.name ?? '' })
		await showAccess(current.document)
		shares.value = await fetchShareRequests(props.id)
		await context?.refreshShares()
	} catch (caught) {
		error.value = caught instanceof ApiError && caught.status === 422
			? Object.values(caught.details).flat()[0] ?? caught.message
			: t('auth.unexpected')
	} finally {
		granting.value = false
	}
}

/** Nouveau propriétaire choisi dans le panneau d'accès (ged-chiffree-9). */
const newOwner = ref<number | null>(null)
/** Panneau des rechiffrements, relu après une révocation forte. */
const reencryptions = ref<InstanceType<typeof ReencryptionPanel> | null>(null)

/** Détenteurs auxquels transférer la propriété : tous sauf le propriétaire actuel. */
const ownerCandidates = computed(() => access.value?.list.holders.filter((holder) => holder.user_id !== access.value?.list.owner_id) ?? [])

/** Transfère la propriété du document affiché au détenteur choisi. */
async function transfer(): Promise<void> {
	const current = access.value
	const target = ownerCandidates.value.find((holder) => holder.user_id === newOwner.value)
	if (current === null || target === undefined) {
		return
	}
	error.value = null
	message.value = null
	try {
		await transferOwnership(current.document.id, target.user_id)
		message.value = t('documents.ownership.transferred', { document: current.document.name, name: target.name })
		await refreshDocuments()
		await showAccess(current.document)
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	}
}

/** Purge définitivement le document affiché, après confirmation. */
async function purge(): Promise<void> {
	const current = access.value
	if (current === null || !globalThis.confirm(t('documents.purge.confirm', { name: current.document.name }))) {
		return
	}
	error.value = null
	message.value = null
	try {
		await purgeDocument(current.document.id)
		message.value = t('documents.purge.done', { name: current.document.name })
		access.value = null
		await refreshDocuments()
		await reencryptions.value?.reload()
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	}
}

/** Relit la liste des documents après un rechiffrement ou une purge du panneau. */
async function refreshDocuments(): Promise<void> {
	const { documents: received, retentionUntil: until } = await fetchDocumentList(props.id, search.value)
	documents.value = received
	retentionUntil.value = until
}

/** Texte cherché dans les métadonnées (ged-chiffree-8) et échéance de rétention. */
const search = ref('')
const retentionUntil = ref<string | null>(null)

/** Lance la recherche sur les métadonnées (nom, type, mots-clés, commentaires). */
async function runSearch(): Promise<void> {
	error.value = null
	try {
		await refreshDocuments()
	} catch {
		error.value = t('auth.unexpected')
	}
}

/** Document dont le panneau de détails est ouvert (mots-clés, commentaires, versions). */
const details = ref<EvidenceDocument | null>(null)

/**
 * Après une modification dans le panneau de détails : relit la liste et,
 * après une nouvelle version, ouvre le panneau sur celle-ci.
 *
 * @param current Nouvelle version courante, le cas échéant.
 */
async function detailsChanged(current?: EvidenceDocument): Promise<void> {
	if (current !== undefined) {
		details.value = current
	}
	await refreshDocuments().catch(() => null)
}

/** Compte dont la révocation est en préparation, mode choisi, envoi en cours. */
const revoking = ref<number | null>(null)
const revocationMode = ref<RevocationMode>('strong')
const revocationBusy = ref(false)

/**
 * Prépare la révocation d'un compte : forte par défaut.
 *
 * @param userId Compte visé.
 */
function prepareRevocation(userId: number): void {
	revoking.value = userId
	revocationMode.value = 'strong'
}

/** Révoque l'accès choisi, puis rafraîchit le panneau et la liste. */
async function revoke(): Promise<void> {
	const current = access.value
	const userId = revoking.value
	if (current === null || userId === null || revocationBusy.value) {
		return
	}
	revocationBusy.value = true
	error.value = null
	message.value = null
	const name = current.list.granted.find((granted) => granted.user_id === userId)?.name ?? ''
	try {
		await revokeAccess(current.document.id, userId, revocationMode.value)
		message.value = t(revocationMode.value === 'strong' ? 'documents.revocation.strongDone' : 'documents.revocation.softDone', { name })
	} catch (caught) {
		if (caught instanceof RekeyFailedError) {
			error.value = t('documents.revocation.rekeyFailed', { name })
		} else if (caught instanceof ApiError && caught.status === 422) {
			error.value = Object.values(caught.details).flat()[0] ?? caught.message
		} else {
			error.value = t('auth.unexpected')
		}
	} finally {
		revocationBusy.value = false
		revoking.value = null
		await showAccess(current.document)
		await refreshDocuments()
		shares.value = await fetchShareRequests(props.id)
		await context?.refreshShares()
		// Un rechiffrement échoué reste à traiter dans « Rechiffrements à traiter ».
		await reencryptions.value?.reload()
	}
}

onBeforeUnmount(closeEvidence)

watch(() => props.id, (id) => {
	closeEvidence()
	documents.value = []
	shares.value = []
	access.value = null
	details.value = null
	search.value = ''
	void load(id)
}, { immediate: true })
</script>

<template>
	<ReencryptionPanel
		ref="reencryptions"
		:test-id="id"
		:can-manage="canManage"
		@changed="refreshDocuments"
	/>
	<section
		v-if="shares.length > 0"
		class="panel shares"
		aria-labelledby="partages-titre"
	>
		<h3
			id="partages-titre"
			class="panel-title"
		>
			<NfIcon name="key" />{{ t('documents.shares.heading') }}
		</h3>
		<p>{{ t('documents.shares.intro') }}</p>
		<ul class="share-list">
			<li
				v-for="request in shares"
				:key="request.id"
			>
				<p>
					<strong>{{ request.beneficiary.name }}</strong>
					—
					{{ request.scope === 'test'
						? t('documents.shares.wholeTest', request.documents.length)
						: request.documents.map((document) => document.name).join(', ') }}
				</p>
				<p>
					{{ t('documents.shares.fingerprint') }}
					<code class="share-fingerprint">{{ groupFingerprint(request.beneficiary.key_fingerprint) }}</code>
				</p>
				<button
					type="button"
					:disabled="sharing !== null"
					:aria-busy="sharing === request.id"
					:aria-label="t('documents.shares.shareWith', { name: request.beneficiary.name })"
					@click="serve(request)"
				>
					<NfIcon name="key" />{{ t('documents.shares.share') }}
				</button>
			</li>
		</ul>
	</section>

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
			<p
				v-if="fileCheck?.executable"
				class="documents-malicious"
			>
				<span
					role="alert"
					class="tag tag-red"
				><NfIcon name="warning" />{{ t('documents.malicious.label') }}</span>
				{{ t('documents.malicious.detected') }}
				<label>
					<input
						v-model="confirmMalicious"
						type="checkbox"
						:disabled="sent !== null"
					>
					{{ t('documents.malicious.confirm') }}
				</label>
			</p>
			<p>
				<button
					type="submit"
					:disabled="file === null || awaitingConfirmation || selectedLinks.length === 0 || sent !== null"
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

		<p v-if="retentionUntil">
			<small>{{ t('documents.retentionUntil', { date: formatDateTime(retentionUntil, locale) }) }}</small>
		</p>
		<form
			role="search"
			class="documents-search"
			@submit.prevent="runSearch"
		>
			<label for="document-recherche">{{ t('documents.search') }}</label>
			<input
				id="document-recherche"
				v-model="search"
				type="search"
				maxlength="100"
			>
			<button type="submit">
				<NfIcon name="search" />{{ t('documents.searchButton') }}
			</button>
		</form>

		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<p v-else-if="documents.length === 0">
			{{ search.trim() === '' ? t('documents.empty') : t('documents.noMatch') }}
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
						<span
							v-if="document.potentially_malicious"
							class="tag tag-red"
						><NfIcon name="warning" />{{ t('documents.malicious.label') }}</span>
						<span
							v-if="document.version > 1"
							class="tag tag-blue"
						>{{ t('documents.details.versionNumber', { version: document.version }) }}</span>
						<br>
						<small v-if="document.keywords.length > 0">{{ document.keywords.join(', ') }}</small>
						<button
							type="button"
							class="link-button"
							:aria-label="t('documents.details.openFor', { name: document.name })"
							@click="details = document"
						>
							{{ t('documents.details.open', document.comments_count) }}
						</button>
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
						<button
							v-if="canManage"
							type="button"
							class="link-button"
							:aria-label="t('documents.shares.manageFor', { name: document.name })"
							@click="showAccess(document)"
						>
							{{ t('documents.shares.manage') }}
						</button>
					</td>
				</tr>
			</tbody>
		</table>
		<p>
			<small>{{ t('documents.previewNote') }}</small>
		</p>
	</section>

	<DocumentDetails
		v-if="details"
		:test-id="id"
		:document="details"
		:policy="policy"
		@changed="detailsChanged"
		@open="open"
		@close="details = null"
	/>

	<section
		v-if="access"
		class="panel"
		aria-labelledby="acces-titre"
	>
		<h3
			id="acces-titre"
			class="panel-title"
		>
			{{ t('documents.shares.accessHeading', { name: access.document.name }) }}
		</h3>
		<p>{{ t('documents.shares.accessIntro') }}</p>
		<ul v-if="access.list.granted.length > 0">
			<li
				v-for="granted in access.list.granted"
				:key="granted.user_id"
			>
				{{ granted.name }}
				<span :class="['tag', granted.has_key ? 'tag-green' : 'tag-yellow']">
					{{ granted.has_key ? t('documents.readable') : t('documents.shareRequested') }}
				</span>
				<button
					v-if="revoking !== granted.user_id"
					type="button"
					class="link-button"
					:aria-label="t('documents.revocation.revokeFor', { name: granted.name })"
					@click="prepareRevocation(granted.user_id)"
				>
					{{ t('documents.revocation.revoke') }}
				</button>
				<form
					v-else
					class="revocation"
					@submit.prevent="revoke"
				>
					<fieldset>
						<legend>{{ t('documents.revocation.legend', { name: granted.name }) }}</legend>
						<label>
							<input
								v-model="revocationMode"
								type="radio"
								value="strong"
							>
							{{ t('documents.revocation.strong') }}
						</label>
						<label>
							<input
								v-model="revocationMode"
								type="radio"
								value="soft"
							>
							{{ t('documents.revocation.soft') }}
						</label>
						<p
							v-if="revocationMode === 'soft'"
							class="revocation-warning"
						>
							<NfIcon name="warning" />{{ t('documents.revocation.softWarning') }}
						</p>
					</fieldset>
					<button
						type="submit"
						:disabled="revocationBusy"
						:aria-busy="revocationBusy"
					>
						{{ t('documents.revocation.confirm') }}
					</button>
					<button
						type="button"
						:disabled="revocationBusy"
						@click="revoking = null"
					>
						{{ t('common.cancel') }}
					</button>
				</form>
			</li>
		</ul>
		<p v-else>
			{{ t('documents.shares.noGrant') }}
		</p>
		<h4>{{ t('documents.ownership.heading') }}</h4>
		<p>{{ t('documents.ownership.owner', { name: access.document.owner ?? '' }) }}</p>
		<form
			v-if="ownerCandidates.length > 0"
			class="documents-upload"
			@submit.prevent="transfer"
		>
			<label for="acces-proprietaire">{{ t('documents.ownership.newOwner') }}</label>
			<select
				id="acces-proprietaire"
				v-model="newOwner"
			>
				<option
					v-for="holder in ownerCandidates"
					:key="holder.user_id"
					:value="holder.user_id"
				>
					{{ holder.name }}
				</option>
			</select>
			<p>
				<button
					type="submit"
					:disabled="newOwner === null"
				>
					{{ t('documents.ownership.transfer') }}
				</button>
			</p>
		</form>
		<p v-else>
			{{ t('documents.ownership.noHolder') }}
		</p>
		<p>
			<button
				type="button"
				@click="purge"
			>
				<NfIcon name="delete" />{{ t('documents.purge.button') }}
			</button>
		</p>
		<form
			v-if="access.list.candidates.length > 0"
			class="documents-upload"
			@submit.prevent="grant"
		>
			<label for="acces-compte">{{ t('documents.shares.account') }}</label>
			<select
				id="acces-compte"
				v-model="grantee"
			>
				<option
					v-for="candidate in access.list.candidates"
					:key="candidate.user_id"
					:value="candidate.user_id"
				>
					{{ candidate.name }}
				</option>
			</select>
			<p>
				<button
					type="submit"
					:disabled="grantee === null || granting"
				>
					{{ t('documents.shares.grant') }}
				</button>
				<button
					type="button"
					@click="access = null"
				>
					<NfIcon name="cancel" />{{ t('documents.close') }}
				</button>
			</p>
		</form>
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
		<p v-else-if="opened.document.potentially_malicious">
			<span
				role="alert"
				class="tag tag-red"
			><NfIcon name="warning" />{{ t('documents.malicious.label') }}</span>
			{{ t('documents.malicious.beforeDownload') }}
		</p>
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

/* Confirmation d'un contenu potentiellement malveillant (13.08). */
.documents-malicious label {
	display: flex;
	gap: 1ch;
	align-items: baseline;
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

.revocation fieldset {
	display: grid;
	gap: 0.25lh;
}

.revocation-warning {
	margin: 0;
	color: var(--peach, inherit);
}

.share-list {
	padding: 0;
	list-style: none;
}

.share-list li + li {
	margin-block-start: 1lh;
}

.share-list p {
	margin: 0;
}

.share-fingerprint {
	overflow-wrap: anywhere;
}

.documents-upload p button {
	margin-inline-end: 1ch;
}
</style>
