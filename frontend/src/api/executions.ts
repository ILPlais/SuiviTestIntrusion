/**
 * Catalogue d'outils et exécutions d'outils (deroulement-6, 11.08 « Outils ») :
 * types renvoyés par l'API, écriture des métadonnées et du contenu chiffré.
 *
 * L'API ne connaît que les métadonnées, en clair. La commande et la sortie
 * forment un contenu unique (utils/executionContent), chiffré dans le Worker
 * pour l'équipe du test et déposé dans la GED, lié à l'exécution : un premier
 * dépôt crée le document, un remplacement en dépose une nouvelle version.
 * Réservé à l'équipe : l'API répond 403 au client final.
 */
import { deleteJson, getJson, postJson, putJson } from './client'
import { openEvidence, saveEvidence, uploadEvidence, uploadVersion } from './documents'
import { decodeContent, encodeContent, type ExecutionContent } from '../utils/executionContent'

/** Outil du catalogue de l'organisation. */
export interface Tool {
	id: string
	name: string
	url: string | null
	command_language: string | null
	output_language: string | null
	/** Dernière version saisie pour cet outil dans le test, pour le pré-remplissage. */
	last_version: string | null
}

/** Catalogue d'outils et réglages d'affichage. */
export interface ToolCatalogue {
	tools: Tool[]
	/** Langages PrismJS admis pour une commande ou une sortie. */
	languages: string[]
	/** Taille affichée d'une sortie, en octets, au-delà de laquelle elle est tronquée. */
	displayLimit: number
	/** Taille maximale d'un fichier importé, en octets (deroulement-7). */
	importMaxSize: number
}

/** Entité liée à une exécution. */
export interface ExecutionLink {
	id: string
	reference?: string | null
	title?: string
	label?: string
	type?: string
}

/** Exécution d'outil (métadonnées et document du contenu). */
export interface ToolExecution {
	id: string
	reference: string
	number: number
	tool: Omit<Tool, 'last_version'>
	tool_version: string | null
	phase_id: string
	author: string | null
	started_at: string
	ended_at: string | null
	command_language: string | null
	output_language: string | null
	origin: 'entry' | 'import'
	import_format: string | null
	import_name: string | null
	tasks: ExecutionLink[]
	vulnerabilities: ExecutionLink[]
	scope_objects: ExecutionLink[]
	/** Document de la GED qui porte le contenu chiffré, ou null avant son dépôt. */
	content: { document_id: string, plain_size: number, has_key: boolean } | null
	can_edit: boolean
	created_at: string | null
}

/** Champs d'une exécution envoyés à l'API. */
export interface ExecutionFields {
	tool_id?: string
	tool_version?: string | null
	phase_id?: string
	started_at?: string
	ended_at?: string | null
	command_language?: string | null
	output_language?: string | null
	task_ids?: string[]
	vulnerability_ids?: string[]
	scope_object_ids?: string[]
	origin?: 'entry' | 'import'
	import_format?: string | null
	import_name?: string | null
}

/** Filtre d'une liste d'exécutions. */
export interface ExecutionFilter {
	task_id?: string
	vulnerability_id?: string
	scope_object_id?: string
}

/**
 * Catalogue d'outils de l'organisation du test.
 *
 * @param testId Test courant.
 * @returns Les outils, les langages admis et la taille d'affichage.
 */
export async function fetchTools(testId: string): Promise<ToolCatalogue> {
	const response = await getJson<{ data: Tool[], meta: { languages: string[], display_limit: number, import_max_size: number } }>(`/tests/${encodeURIComponent(testId)}/tools`)

	return { tools: response.data, languages: response.meta.languages, displayLimit: response.meta.display_limit, importMaxSize: response.meta.import_max_size }
}

/**
 * Ajoute un outil au catalogue.
 *
 * @param testId Test courant (son organisation reçoit l'outil).
 * @param fields Nom, lien et langages par défaut.
 * @returns L'outil créé.
 */
export async function createTool(testId: string, fields: Pick<Tool, 'name' | 'url' | 'command_language' | 'output_language'>): Promise<Tool> {
	return (await postJson<{ data: Tool }>(`/tests/${encodeURIComponent(testId)}/tools`, fields)).data
}

/**
 * Exécutions d'un test, de la plus récente à la plus ancienne.
 *
 * @param testId Test courant.
 * @param filter Tâche, vulnérabilité ou cible liée.
 * @returns Les exécutions et la taille d'affichage.
 */
export async function fetchExecutions(testId: string, filter: ExecutionFilter = {}): Promise<{ executions: ToolExecution[], displayLimit: number }> {
	const query = new URLSearchParams()
	for (const [key, value] of Object.entries(filter)) {
		if (typeof value === 'string') {
			query.set(`filter[${key}]`, value)
		}
	}
	const suffix = query.size > 0 ? `?${query.toString()}` : ''
	const response = await getJson<{ data: ToolExecution[], meta: { display_limit: number } }>(`/tests/${encodeURIComponent(testId)}/executions${suffix}`)

	return { executions: response.data, displayLimit: response.meta.display_limit }
}

/**
 * Déclare une exécution.
 *
 * @param testId Test courant.
 * @param fields Métadonnées et liens.
 * @returns L'exécution créée.
 */
export async function createExecution(testId: string, fields: ExecutionFields): Promise<ToolExecution> {
	return (await postJson<{ data: ToolExecution }>(`/tests/${encodeURIComponent(testId)}/executions`, fields)).data
}

/**
 * Modifie les métadonnées et les liens d'une exécution.
 *
 * @param id Exécution.
 * @param fields Champs modifiés.
 * @returns L'exécution à jour.
 */
export async function updateExecution(id: string, fields: ExecutionFields): Promise<ToolExecution> {
	return (await putJson<{ data: ToolExecution }>(`/executions/${encodeURIComponent(id)}`, fields)).data
}

/**
 * Supprime une exécution ; son document reste dans la GED, rattaché au test.
 *
 * @param id Exécution.
 */
export async function deleteExecution(id: string): Promise<void> {
	await deleteJson(`/executions/${encodeURIComponent(id)}`)
}

/**
 * Chiffre la commande et la sortie pour l'équipe du test et les dépose dans la
 * GED : premier document de l'exécution, ou nouvelle version du document.
 *
 * @param execution Exécution du contenu.
 * @param testId Test de l'exécution.
 * @param content Commande et sortie en clair.
 */
export async function saveExecutionContent(execution: ToolExecution, testId: string, content: ExecutionContent): Promise<void> {
	const file = new File([encodeContent(content)], `${execution.reference}.json`, { type: 'text/plain' })
	// Texte saisi ici, jamais un fichier choisi : pas d'exécutable possible.
	const check = { type: 'text/plain', executable: false }
	if (execution.content === null) {
		await uploadEvidence(testId, file, [{ type: 'tool_execution', id: execution.id }], check, false)
	} else {
		await uploadVersion(execution.content.document_id, file, check, false)
	}
}

/**
 * Déchiffre le contenu d'une exécution dans le Worker de session.
 *
 * @param documentId Document du contenu.
 * @returns La commande, la sortie et le texte déchiffré complet.
 */
export async function openExecutionContent(documentId: string): Promise<ExecutionContent & { plain: Blob }> {
	const { plain } = await openEvidence(documentId)

	return { ...decodeContent(await plain.text()), plain }
}

/**
 * Enregistre la sortie complète sur le disque de l'utilisateur.
 *
 * @param execution Exécution.
 * @param output Sortie déchiffrée.
 */
export function downloadOutput(execution: ToolExecution, output: string): void {
	const name = execution.import_name ?? `${execution.reference}-${execution.tool.name}.txt`
	saveEvidence(new Blob([output], { type: 'text/plain' }), name)
}

/**
 * Chiffre un fichier importé tel quel et le dépose comme contenu de
 * l'exécution (deroulement-7) : il reste téléchargeable, jamais modifiable.
 * Un fichier XML est du texte : il est déposé comme tel.
 *
 * @param execution Exécution importée.
 * @param testId Test de l'exécution.
 * @param file Fichier choisi par le testeur.
 */
export async function saveImportedFile(execution: ToolExecution, testId: string, file: File): Promise<void> {
	await uploadEvidence(testId, file, [{ type: 'tool_execution', id: execution.id }], { type: 'text/plain', executable: false }, false)
}

/**
 * Déclare un port ouvert comme service d'une machine du périmètre.
 *
 * @param testId Test du périmètre.
 * @param hostId Machine du service.
 * @param service Protocole, port, nom et version reconnus.
 * @param service.protocol Protocole du port.
 * @param service.port Numéro du port.
 * @param service.name Nom du service reconnu, ou null.
 * @param service.version Produit et version reconnus, ou null.
 */
export async function createService(testId: string, hostId: string, service: { protocol: 'tcp' | 'udp', port: number, name: string | null, version: string | null }): Promise<void> {
	await postJson(`/tests/${encodeURIComponent(testId)}/scope-objects`, {
		type: 'service',
		parent_id: hostId,
		protocol: service.protocol,
		port: service.port,
		name: service.name?.slice(0, 64) ?? null,
		version: service.version?.slice(0, 255) ?? null,
	})
}

/**
 * Signale au chef de projet les machines exclues du périmètre touchées par un
 * balayage importé.
 *
 * @param id Exécution importée.
 * @param scopeObjectIds Machines exclues rapprochées.
 * @returns Le nombre de chefs de projet mentionnés.
 */
export async function reportExcludedTargets(id: string, scopeObjectIds: string[]): Promise<number> {
	return (await postJson<{ data: { notified: number } }>(`/executions/${encodeURIComponent(id)}/excluded-targets`, { scope_object_ids: scopeObjectIds })).data.notified
}
