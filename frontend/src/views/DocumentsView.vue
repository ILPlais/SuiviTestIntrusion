<!--
	Documents d'un test (ged-chiffree-3, 11.11, maquette 11 de 15.01) : liste
	des documents avec leurs liens et leur accès ; le dépôt d'une preuve,
	chiffrée dans le navigateur pour l'équipe du test, s'ouvre à la demande.

	Sous la liste, un seul panneau à la fois : aperçu, détails ou accès du
	document dont la ligne est marquée. Seule exception : une version ouverte
	depuis les détails s'affiche au-dessus d'eux.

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
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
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
import ActionIcon from '../components/ActionIcon.vue'
import CheckMenu from '../components/CheckMenu.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import ReencryptionPanel from '../components/ReencryptionPanel.vue'
import DocumentDetails from '../components/DocumentDetails.vue'
import NfIcon from '../components/NfIcon.vue'
import { CryptoError } from '../crypto'
import { useAuthStore } from '../stores/auth'
import { formatDateTime } from '../utils/dates'
import { previewOf, type EvidencePreview } from '../utils/evidencePreview'
import { checkFile, type FileCheck, type UploadPolicy } from '../utils/fileCheck'
import { vFocusFirst } from '../utils/focusFirst'
import { formatSize } from '../utils/sizes'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t, locale } = useI18n()
const auth = useAuthStore()
/** Contexte du gabarit : test chargé (phases). */
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

const documents = ref<EvidenceDocument[]>([])
const vulnerabilities = ref<Vulnerability[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/** Vrai quand le formulaire de dépôt est ouvert ; son erreur s'affiche avec lui. */
const depositing = ref(false)
const uploadError = ref<string | null>(null)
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
		{ value: linkKey({ type: 'test', id: current.id }), short: t('documents.wholeTest'), label: t('documents.wholeTest') },
		...current.phases.map((phase) => {
			const label = phaseLabel(phase, t)
			return { value: linkKey({ type: 'phase', id: phase.id }), short: t('documents.phase', { phase: label }), label, group: t('documents.linkPhases') }
		}),
		...vulnerabilities.value.map((vulnerability) => ({
			value: linkKey({ type: 'vulnerability', id: vulnerability.id }),
			short: vulnerability.reference,
			label: `${vulnerability.reference} — ${vulnerability.title}`,
			group: t('documents.linkVulnerabilities'),
		})),
	]
})

/** Libellé court de chaque lien, pour la liste. */
const linkLabels = computed(() => new Map(linkOptions.value.map((option) => [option.value, option.short])))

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

/** Referme le formulaire de dépôt et oublie la saisie. */
function closeUpload(): void {
	depositing.value = false
	file.value = null
	fileCheck.value = null
	confirmMalicious.value = false
	selectedLinks.value = [linkKey({ type: 'test', id: props.id })]
	uploadError.value = null
}

/** Ouvre le formulaire de dépôt, ou le referme s'il est ouvert. */
function toggleUpload(): void {
	if (depositing.value) {
		closeUpload()
		return
	}
	message.value = null
	depositing.value = true
}

/**
 * Retient le fichier choisi.
 *
 * @param event Changement du champ de fichier.
 */
async function choose(event: Event): Promise<void> {
	const input = event.target as HTMLInputElement
	const chosen = input.files?.[0] ?? null
	file.value = null
	fileCheck.value = null
	confirmMalicious.value = false
	uploadError.value = null
	if (chosen === null || policy.value === null) {
		return
	}
	// Contrôle avant tout chiffrement (13.08) : vrai type, exécutable, taille.
	const check = await checkFile(chosen, policy.value)
	// Formulaire refermé pendant le contrôle : le fichier est oublié, mais un refus reste signalé.
	const abandoned = fileInput.value !== input
	if (check.rejection !== null) {
		if (!abandoned) {
			uploadError.value = t(`documents.rejections.${check.rejection}`, {
				name: chosen.name,
				type: check.type,
				max: formatSize(policy.value.max_file_size, locale.value),
			})
			input.value = ''
		}
		// Signalé pour l'audit ; un échec du signalement ne change rien au refus.
		await reportRejection(props.id, chosen, check.type, check.rejection).catch(() => null)
		return
	}
	if (!abandoned) {
		file.value = chosen
		fileCheck.value = check
	}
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

/** Chiffre et dépose le fichier choisi, referme le formulaire, puis recharge la liste. */
async function upload(): Promise<void> {
	const chosen = file.value
	const check = fileCheck.value
	if (chosen === null || check === null || awaitingConfirmation.value || selectedLinks.value.length === 0 || sent.value !== null) {
		return
	}
	uploadError.value = null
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
		closeUpload()
	} catch (caught) {
		uploadError.value = failureMessage(caught)
		return
	} finally {
		sent.value = null
	}
	await runSearch()
	// Un nouveau document peut n'avoir qu'un détenteur (équipe sans autre clé).
	await reencryptions.value?.reload()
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
/** Document en cours de déchiffrement ; null si l'ouverture est abandonnée. */
const opening = ref<string | null>(null)
const openError = ref<string | null>(null)

/** Ferme le document ouvert, ou en cours d'ouverture, et libère l'URL de son aperçu. */
function closeEvidence(): void {
	if (opened.value?.imageUrl) {
		URL.revokeObjectURL(opened.value.imageUrl)
	}
	opened.value = null
	opening.value = null
	openError.value = null
}

/** Envoi d'une nouvelle version en cours dans le panneau de détails. */
const sendingVersion = ref(false)
/**
 * Vrai pendant une opération longue d'un panneau (nouvelle version, révocation) :
 * le fermer, ou en ouvrir un autre, perdrait son résultat ou son échec.
 */
const panelBusy = computed(() => sendingVersion.value || revocationBusy.value || granting.value)

/** Ferme le panneau ouvert sous la liste : un seul à la fois. */
function closePanels(): void {
	closeEvidence()
	closeAccess()
	details.value = null
}

/**
 * Amène à l'écran un panneau ouvert sous la liste, souvent hors de la vue, et
 * donne le focus à son titre.
 *
 * @param id Identifiant HTML du titre du panneau, ou d'un message.
 */
async function reveal(id: string): Promise<void> {
	await nextTick()
	const target = globalThis.document.getElementById(id)
	target?.focus({ preventScroll: true })
	// scrollIntoView est absent de jsdom (tests unitaires).
	const panel = target?.closest('.panel') ?? target
	panel?.scrollIntoView?.({ block: 'start' })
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
 * @param document Document de la liste, ou version ouverte depuis les détails.
 */
async function open(document: EvidenceDocument): Promise<void> {
	closeEvidence()
	opening.value = document.id
	try {
		const { plain } = await openEvidence(document.id)
		// Jamais d'aperçu pour un contenu potentiellement malveillant (13.08).
		const preview: EvidencePreview = document.potentially_malicious ? { kind: 'none' } : await previewOf(plain, document.mime)
		// Un autre panneau a été ouvert entre-temps : le clair est abandonné.
		if (opening.value !== document.id) {
			return
		}
		// L'image affichée porte le type reconnu à sa signature, jamais le type déclaré.
		const imageUrl = preview.kind === 'image' ? URL.createObjectURL(new Blob([plain], { type: preview.type })) : null
		opened.value = { document, plain, preview, imageUrl }
	} catch (caught) {
		if (opening.value === document.id) {
			openError.value = openFailure(caught)
		}
	} finally {
		if (opening.value === document.id) {
			opening.value = null
			await reveal(openError.value === null ? 'document-ouvert-titre' : 'document-erreur')
		}
	}
}

/**
 * Ouvre un document depuis la liste : son aperçu remplace le panneau ouvert,
 * sauf ses propres détails, où un commentaire peut être en cours de saisie.
 *
 * @param document Document de la liste.
 */
async function openFromList(document: EvidenceDocument): Promise<void> {
	if (details.value?.group_id === document.group_id) {
		closeEvidence()
	} else {
		closePanels()
	}
	await open(document)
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
/** Document dont le panneau d'accès est demandé : une réponse arrivée après sa fermeture est ignorée. */
let accessId: string | null = null
/** Formulaire ouvert dans le panneau d'accès : un seul à la fois, révocation comprise. */
const accessForm = ref<'grant' | 'owner' | null>(null)
/** Messages du panneau d'accès, affichés dans ce panneau. */
const accessError = ref<string | null>(null)
const accessMessage = ref<string | null>(null)
const grantee = ref<number | null>(null)
const granting = ref(false)

/** Referme le formulaire ouvert dans le panneau d'accès. */
function closeAccessForm(): void {
	accessForm.value = null
	revoking.value = null
	accessError.value = null
}

/** Ferme le panneau d'accès. */
function closeAccess(): void {
	closeAccessForm()
	accessMessage.value = null
	access.value = null
	accessId = null
}

/**
 * Lit les accès d'un document et les comptes auxquels l'ouvrir.
 *
 * @param document Document dont le panneau d'accès est ouvert.
 */
async function loadAccess(document: EvidenceDocument): Promise<void> {
	try {
		const list = await fetchDocumentAccess(document.id)
		if (accessId === document.id) {
			// Fiche relue avec la liste : le propriétaire a pu changer.
			access.value = { document: documents.value.find((entry) => entry.id === document.id) ?? document, list }
		}
	} catch {
		if (accessId === document.id) {
			closeAccess()
			error.value = t('auth.unexpected')
		}
	}
}

/**
 * Ouvre le panneau d'accès d'un document.
 *
 * @param document Document de la liste.
 */
async function showAccess(document: EvidenceDocument): Promise<void> {
	closePanels()
	error.value = null
	accessId = document.id
	await loadAccess(document)
	if (accessId === document.id) {
		await reveal('acces-titre')
	}
}

/**
 * Ouvre un formulaire du panneau d'accès, sur son premier choix.
 *
 * @param form Ouverture à un autre compte, ou transfert de propriété.
 */
function openAccessForm(form: 'grant' | 'owner'): void {
	closeAccessForm()
	accessMessage.value = null
	grantee.value = access.value?.list.candidates[0]?.user_id ?? null
	newOwner.value = ownerCandidates.value[0]?.user_id ?? null
	accessForm.value = form
}

/** Ouvre le document au compte choisi : une demande de partage part aux détenteurs. */
async function grant(): Promise<void> {
	const current = access.value
	if (current === null || grantee.value === null || granting.value) {
		return
	}
	granting.value = true
	accessError.value = null
	accessMessage.value = null
	try {
		const granted = await grantDocumentAccess(current.document.id, grantee.value)
		accessMessage.value = t('documents.shares.granted', { name: granted.name ?? '' })
		accessForm.value = null
		await loadAccess(current.document)
		shares.value = await fetchShareRequests(props.id)
		await context?.refreshShares()
	} catch (caught) {
		accessError.value = caught instanceof ApiError && caught.status === 422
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
	accessError.value = null
	accessMessage.value = null
	try {
		await transferOwnership(current.document.id, target.user_id)
		accessMessage.value = t('documents.ownership.transferred', { document: current.document.name, name: target.name })
		accessForm.value = null
		await refreshDocuments()
		await loadAccess(current.document)
	} catch (caught) {
		accessError.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	}
}

/** Purge définitivement le document affiché, après confirmation. */
async function purge(): Promise<void> {
	const current = access.value
	if (current === null || !globalThis.confirm(t('documents.purge.confirm', { name: current.document.name }))) {
		return
	}
	accessError.value = null
	accessMessage.value = null
	message.value = null
	try {
		await purgeDocument(current.document.id)
	} catch (caught) {
		accessError.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
		return
	}
	message.value = t('documents.purge.done', { name: current.document.name })
	closeAccess()
	await runSearch()
	await reencryptions.value?.reload()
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

/** Document affiché sous la liste, toutes versions confondues : sa ligne est marquée. */
const currentGroup = computed(() => opened.value?.document.group_id ?? details.value?.group_id ?? access.value?.document.group_id ?? null)

/**
 * Ouvre le panneau de détails d'un document.
 *
 * @param document Document de la liste.
 */
async function showDetails(document: EvidenceDocument): Promise<void> {
	closePanels()
	details.value = document
	await reveal('details-titre')
}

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
	closeAccessForm()
	accessMessage.value = null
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
	accessError.value = null
	accessMessage.value = null
	const name = current.list.granted.find((granted) => granted.user_id === userId)?.name ?? ''
	try {
		await revokeAccess(current.document.id, userId, revocationMode.value)
		accessMessage.value = t(revocationMode.value === 'strong' ? 'documents.revocation.strongDone' : 'documents.revocation.softDone', { name })
		revoking.value = null
	} catch (caught) {
		if (caught instanceof RekeyFailedError) {
			// L'accès est retiré : seul le rechiffrement reste à faire.
			accessError.value = t('documents.revocation.rekeyFailed', { name })
			revoking.value = null
		} else if (caught instanceof ApiError && caught.status === 422) {
			accessError.value = Object.values(caught.details).flat()[0] ?? caught.message
		} else {
			accessError.value = t('auth.unexpected')
		}
	} finally {
		revocationBusy.value = false
		await loadAccess(current.document)
		await refreshDocuments()
		shares.value = await fetchShareRequests(props.id)
		await context?.refreshShares()
		// Un rechiffrement échoué reste à traiter dans « Rechiffrements à traiter ».
		await reencryptions.value?.reload()
	}
}

onBeforeUnmount(closeEvidence)

// Le clair d'une preuve ouverte ne survit pas au verrouillage du coffre.
watch(() => auth.vaultUnlocked, (unlocked) => {
	if (!unlocked) {
		closeEvidence()
	}
})

watch(() => props.id, (id) => {
	closePanels()
	closeUpload()
	documents.value = []
	shares.value = []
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
		<div class="toolbar">
			<button
				type="button"
				:class="{ quiet: depositing }"
				:aria-expanded="depositing"
				:disabled="policy === null || sent !== null"
				@click="toggleUpload"
			>
				<NfIcon name="upload" />{{ t('documents.openUpload') }}
			</button>
			<span class="spacer" />
			<form
				role="search"
				class="toolbar documents-search"
				@submit.prevent="runSearch"
			>
				<label for="document-recherche">{{ t('documents.search') }}</label>
				<input
					id="document-recherche"
					v-model="search"
					type="search"
					maxlength="100"
				>
				<button
					type="submit"
					class="quiet"
				>
					<NfIcon name="search" />{{ t('documents.searchButton') }}
				</button>
			</form>
		</div>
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
			v-if="depositing"
			v-focus-first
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
			<div
				v-if="fileCheck?.executable"
				class="warn checks-column"
			>
				<p>
					<span
						role="alert"
						class="tag tag-red"
					><NfIcon name="warning" />{{ t('documents.malicious.label') }}</span>
					{{ t('documents.malicious.detected') }}
				</p>
				<label>
					<input
						v-model="confirmMalicious"
						type="checkbox"
						:disabled="sent !== null"
					>
					{{ t('documents.malicious.confirm') }}
				</label>
			</div>
			<CheckMenu
				id="document-liens"
				v-model="selectedLinks"
				:label="t('documents.linkedTo')"
				:options="linkOptions"
				:exclusive="linkKey({ type: 'test', id })"
				:disabled="sent !== null"
			/>
			<small><NfIcon name="key" />{{ t('documents.encryptedForTeam') }}</small>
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
			<p
				v-if="uploadError"
				role="alert"
			>
				{{ uploadError }}
			</p>
			<div class="form-actions">
				<button
					type="submit"
					:disabled="file === null || awaitingConfirmation || selectedLinks.length === 0 || sent !== null"
				>
					<NfIcon name="upload" />{{ t('documents.upload') }}
				</button>
				<button
					type="button"
					class="quiet"
					:disabled="sent !== null"
					@click="closeUpload"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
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
					<th scope="col">
						{{ t('documents.actions') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="document in documents"
					:key="document.id"
					:aria-current="document.group_id === currentGroup ? 'true' : undefined"
				>
					<td>
						<button
							v-if="document.has_key"
							type="button"
							class="link-button"
							:disabled="opening !== null || panelBusy"
							:aria-busy="opening === document.id"
							@click="openFromList(document)"
						>
							{{ document.name }}
						</button>
						<template v-else>
							{{ document.name }}
						</template>
						<div
							v-if="document.potentially_malicious || document.version > 1 || document.keywords.length > 0 || document.comments_count > 0"
							class="document-marks"
						>
							<span
								v-if="document.potentially_malicious"
								class="tag tag-red"
							><NfIcon name="warning" />{{ t('documents.malicious.label') }}</span>
							<span
								v-if="document.version > 1"
								class="tag tag-blue"
							>{{ t('documents.details.versionNumber', { version: document.version }) }}</span>
							<span
								v-for="keyword in document.keywords"
								:key="keyword"
								class="tag tag-outline"
							>{{ keyword }}</span>
							<small v-if="document.comments_count > 0">{{ t('documents.details.commentCount', document.comments_count) }}</small>
						</div>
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
					<td class="row-actions">
						<button
							type="button"
							:disabled="panelBusy"
							:aria-label="t('documents.details.openFor', { name: document.name })"
							@click="showDetails(document)"
						>
							{{ t('documents.details.open') }}
						</button>
						<button
							v-if="canManage"
							type="button"
							:disabled="panelBusy"
							:aria-label="t('documents.shares.manageFor', { name: document.name })"
							@click="showAccess(document)"
						>
							{{ t('documents.shares.manage') }}
						</button>
					</td>
				</tr>
			</tbody>
		</table>
		<p v-if="retentionUntil">
			<small>{{ t('documents.retentionUntil', { date: formatDateTime(retentionUntil, locale) }) }}</small>
		</p>
		<p>
			<small>{{ t('documents.previewNote') }}</small>
		</p>
	</section>

	<p
		v-if="openError"
		id="document-erreur"
		role="alert"
		tabindex="-1"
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
			tabindex="-1"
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
		<div class="form-actions">
			<button
				type="button"
				@click="saveEvidence(opened.plain, opened.document.name)"
			>
				<NfIcon name="save" />{{ t('documents.download') }}
			</button>
			<button
				type="button"
				class="quiet"
				@click="closeEvidence"
			>
				<NfIcon name="cancel" />{{ t('documents.close') }}
			</button>
		</div>
	</section>

	<DocumentDetails
		v-if="details"
		:key="details.group_id"
		:test-id="id"
		:document="details"
		:policy="policy"
		@changed="detailsChanged"
		@open="open"
		@close="details = null"
		@sending="sendingVersion = $event"
	/>

	<section
		v-if="access"
		class="panel"
		aria-labelledby="acces-titre"
	>
		<h3
			id="acces-titre"
			class="panel-title"
			tabindex="-1"
		>
			{{ t('documents.shares.accessHeading', { name: access.document.name }) }}
		</h3>
		<p
			v-if="accessError"
			role="alert"
		>
			{{ accessError }}
		</p>
		<p
			v-if="accessMessage"
			role="status"
		>
			{{ accessMessage }}
		</p>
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
					v-focus-first
					@submit.prevent="revoke"
				>
					<fieldset>
						<legend>{{ t('documents.revocation.legend', { name: granted.name }) }}</legend>
						<div class="checks-column">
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
								class="warn"
							>
								<NfIcon name="warning" />{{ t('documents.revocation.softWarning') }}
							</p>
						</div>
					</fieldset>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="revocationBusy"
							:aria-busy="revocationBusy"
						>
							{{ t('documents.revocation.confirm') }}
						</button>
						<button
							type="button"
							class="quiet"
							:disabled="revocationBusy"
							@click="closeAccessForm"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>
			</li>
		</ul>
		<p v-else>
			{{ t('documents.shares.noGrant') }}
		</p>
		<p v-if="access.list.candidates.length === 0">
			{{ t('documents.shares.noCandidate') }}
		</p>
		<button
			v-else-if="accessForm !== 'grant'"
			type="button"
			class="quiet"
			@click="openAccessForm('grant')"
		>
			<ActionIcon name="create" />{{ t('documents.shares.open') }}
		</button>
		<form
			v-else
			v-focus-first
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
			<div class="form-actions">
				<button
					type="submit"
					:disabled="grantee === null || granting"
				>
					{{ t('documents.shares.grant') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="closeAccessForm"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>

		<div class="toolbar access-owner">
			<p>{{ t('documents.ownership.owner', { name: access.document.owner ?? t('documents.unknownOwner') }) }}</p>
			<small v-if="ownerCandidates.length === 0">{{ t('documents.ownership.noHolder') }}</small>
			<button
				v-else-if="accessForm !== 'owner'"
				type="button"
				class="quiet"
				@click="openAccessForm('owner')"
			>
				{{ t('documents.ownership.open') }}
			</button>
		</div>
		<form
			v-if="accessForm === 'owner' && ownerCandidates.length > 0"
			v-focus-first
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
			<div class="form-actions">
				<button
					type="submit"
					:disabled="newOwner === null"
				>
					{{ t('documents.ownership.transfer') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="closeAccessForm"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
			</div>
		</form>

		<div class="toolbar access-end">
			<button
				type="button"
				class="quiet"
				:disabled="panelBusy"
				@click="closeAccess"
			>
				<ActionIcon name="cancel" />{{ t('documents.close') }}
			</button>
			<span class="spacer" />
			<button
				type="button"
				class="danger"
				:disabled="panelBusy"
				@click="purge"
			>
				<ActionIcon name="delete" />{{ t('documents.purge.button') }}
			</button>
		</div>
	</section>
</template>

<style scoped>
/* Dépôt ouvert à la demande : un cadre discret le sépare de la liste. */
.documents-upload {
	padding: 0.5lh 1.5ch;
	border: 1px solid var(--surface1);
	border-radius: 6px;
}

/* Recherche sur la ligne du bouton de dépôt. */
.documents-search input {
	width: 30ch;
	margin-block-start: 0;
}

/* Ligne du document affiché sous la liste : fond et nom en gras. */
tr[aria-current='true'] td {
	background-color: var(--mantle);
}

tr[aria-current='true'] .link-button {
	font-weight: var(--font-weight-bold);
}

/* Étiquettes, mots-clés et commentaires, sous le nom du document. */
.document-marks {
	display: flex;
	flex-wrap: wrap;
	gap: 0.2lh 1ch;
	margin-block-start: 0.2lh;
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

.evidence-facts dd {
	margin: 0;
	overflow-wrap: anywhere;
}

/* Propriété et fin du panneau d'accès, détachées des accès accordés. */
.access-owner,
.access-end {
	margin-block-start: 0.5lh;
}

.share-list {
	display: flex;
	flex-direction: column;
	gap: 1lh;
	padding: 0;
}

/* Le tiret de liste de WebTUI occuperait seul une ligne au-dessus du nom. */
.share-list li::before {
	content: none;
}

.share-list p {
	margin: 0;
}

.share-fingerprint {
	overflow-wrap: anywhere;
}
</style>
