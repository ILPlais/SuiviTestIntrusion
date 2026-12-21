/**
 * Contenu d'une exécution d'outil (deroulement-6, 11.08 « Confidentialité ») :
 * la commande et la sortie forment un texte unique, chiffré dans le navigateur
 * puis déposé dans la GED (13.01).
 *
 * Le contenu est une enveloppe JSON `{ version, command, output }`. La GED
 * garde en clair la taille d'origine des documents : comme pour un secret de
 * compte (utils/accountSecret), l'enveloppe est complétée d'espaces jusqu'à un
 * multiple de `CONTENT_BLOCK` octets, pour qu'une commande courte ne livre pas
 * sa longueur exacte.
 */

/** Taille d'un bloc, en octets UTF-8. */
export const CONTENT_BLOCK = 1024

/** Commande (facultative) et sortie d'une exécution. */
export interface ExecutionContent {
	command: string | null
	output: string
}

/** Enveloppe JSON du contenu ; `version` permet de faire évoluer le format. */
interface ContentEnvelope {
	version: 1
	command: string | null
	output: string
}

/**
 * Texte clair à chiffrer : enveloppe JSON complétée d'espaces jusqu'à un
 * multiple de `CONTENT_BLOCK` octets.
 *
 * @param content Commande et sortie saisies.
 * @returns Le texte clair.
 */
export function encodeContent(content: ExecutionContent): string {
	const envelope: ContentEnvelope = { version: 1, command: content.command === '' ? null : content.command, output: content.output }
	const json = JSON.stringify(envelope)
	const bytes = new TextEncoder().encode(json).length
	const size = Math.max(1, Math.ceil(bytes / CONTENT_BLOCK)) * CONTENT_BLOCK

	// Espaces ASCII : un octet chacun, ignorés par JSON.parse.
	return json + ' '.repeat(size - bytes)
}

/**
 * Contenu d'un texte déchiffré. Un texte qui n'est pas une enveloppe (fichier
 * importé, deroulement-7) est la sortie elle-même, sans commande.
 *
 * @param text Texte clair déchiffré.
 * @returns La commande et la sortie.
 */
export function decodeContent(text: string): ExecutionContent {
	try {
		const parsed: unknown = JSON.parse(text)
		if (typeof parsed === 'object' && parsed !== null && (parsed as Partial<ContentEnvelope>).version === 1 && typeof (parsed as Partial<ContentEnvelope>).output === 'string') {
			const envelope = parsed as ContentEnvelope

			return { command: typeof envelope.command === 'string' ? envelope.command : null, output: envelope.output }
		}
	} catch {
		// Pas une enveloppe : texte brut.
	}

	return { command: null, output: text }
}

/**
 * Début d'un texte limité à une taille en octets UTF-8, sans couper un
 * caractère : l'affichage d'une sortie volumineuse est tronqué (11.08).
 *
 * @param text Texte complet.
 * @param limit Taille maximale affichée, en octets.
 * @returns Le texte affiché et l'indication d'une troncature.
 */
export function truncateUtf8(text: string, limit: number): { text: string, truncated: boolean } {
	const bytes = new TextEncoder().encode(text)
	if (bytes.length <= limit) {
		return { text, truncated: false }
	}
	// Recule jusqu'au début d'un caractère : un octet de continuation vaut 10xxxxxx.
	let end = Math.max(0, limit)
	while (end > 0 && ((bytes[end] ?? 0) & 0xc0) === 0x80) {
		end--
	}

	return { text: new TextDecoder().decode(bytes.subarray(0, end)), truncated: true }
}
