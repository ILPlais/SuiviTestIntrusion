/**
 * Aperçu d'une preuve déchiffrée (ged-chiffree-4, 13.04, Aperçus des preuves
 * déchiffrées) : seuls s'affichent les images PNG, JPEG, WebP et GIF (`<img>`
 * sur une URL `blob:`) et le texte (`textContent`, taille limitée) ; tout autre
 * type se télécharge, en `application/octet-stream`.
 *
 * Le type déclaré au dépôt vient de l'utilisateur : une image n'est affichée
 * que si ses premiers octets la confirment (signature), et le Blob affiché
 * porte le type reconnu, jamais le type déclaré. Une URL `blob:` de contenu
 * déchiffré ne s'ouvre jamais dans un onglet ou un cadre.
 */

/** Types d'image affichables. */
export type ImageType = 'image/png' | 'image/jpeg' | 'image/webp' | 'image/gif'

/** Taille maximale du texte affiché (au-delà, tronqué). */
export const TEXT_PREVIEW_LIMIT = 256 * 1024

/** Aperçu retenu pour une preuve. */
export type EvidencePreview =
	| { kind: 'image', type: ImageType }
	| { kind: 'text', text: string, truncated: boolean }
	| { kind: 'none' }

/**
 * Reconnaît une image affichable à sa signature.
 *
 * @param head Premiers octets du fichier (12 au moins).
 * @returns Le type reconnu, ou null.
 */
export function sniffImage(head: Uint8Array): ImageType | null {
	/**
	 * Vrai si les octets attendus figurent à la position donnée.
	 *
	 * @param bytes Octets attendus.
	 * @param offset Position dans l'en-tête.
	 * @returns Vrai s'ils y figurent.
	 */
	function starts(bytes: number[], offset = 0): boolean {
		return bytes.every((byte, index) => head[offset + index] === byte)
	}
	if (starts([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])) {
		return 'image/png'
	}
	if (starts([0xff, 0xd8, 0xff])) {
		return 'image/jpeg'
	}
	if (starts([0x47, 0x49, 0x46, 0x38]) && (head[4] === 0x37 || head[4] === 0x39) && head[5] === 0x61) {
		return 'image/gif'
	}
	if (starts([0x52, 0x49, 0x46, 0x46]) && starts([0x57, 0x45, 0x42, 0x50], 8)) {
		return 'image/webp'
	}

	return null
}

/**
 * Vrai si le type déclaré relève du texte affichable : `text/*` sauf HTML et
 * XML (qui restent en téléchargement, 13.04), et JSON.
 *
 * @param mime Type déclaré au dépôt.
 * @returns Vrai pour un texte affichable.
 */
export function isTextType(mime: string): boolean {
	const type = mime.split(';')[0]?.trim().toLowerCase() ?? ''
	if (type === 'application/json') {
		return true
	}

	return type.startsWith('text/') && !['text/html', 'text/xml', 'text/xsl'].includes(type)
}

/**
 * Choisit l'aperçu d'une preuve déchiffrée.
 *
 * @param plain Clair déchiffré.
 * @param mime Type déclaré au dépôt.
 * @returns L'aperçu : image (type reconnu), texte (tronqué au besoin) ou aucun.
 */
export async function previewOf(plain: Blob, mime: string): Promise<EvidencePreview> {
	const image = sniffImage(new Uint8Array(await plain.slice(0, 16).arrayBuffer()))
	if (image !== null) {
		return { kind: 'image', type: image }
	}
	if (isTextType(mime)) {
		const truncated = plain.size > TEXT_PREVIEW_LIMIT
		const bytes = await plain.slice(0, TEXT_PREVIEW_LIMIT).arrayBuffer()
		// Caractère de remplacement pour un octet invalide ou une coupure au milieu d'un caractère.
		return { kind: 'text', text: new TextDecoder('utf-8').decode(bytes), truncated }
	}

	return { kind: 'none' }
}
