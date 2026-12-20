/**
 * Mise en forme du secret d'un compte de test avant son chiffrement
 * (engagement-7, 13.01).
 *
 * La GED conserve en clair la taille d'origine des documents (`plain_size`), et
 * le chiffré suit la taille du clair. Déposé tel quel, un mot de passe livrerait
 * donc sa longueur exacte au serveur et à tous les lecteurs de la liste. Le
 * secret est enveloppé en JSON puis complété d'espaces jusqu'à un multiple de
 * `SECRET_BLOCK` octets : seule la tranche de taille reste visible.
 */

/** Taille d'un bloc, en octets UTF-8 : tout secret usuel tient dans un bloc. */
export const SECRET_BLOCK = 1024

/** Enveloppe JSON du secret ; `version` permet de faire évoluer le format. */
interface SecretEnvelope {
	version: 1
	secret: string
}

/**
 * Texte clair à chiffrer : enveloppe JSON complétée d'espaces jusqu'à un
 * multiple de `SECRET_BLOCK` octets.
 *
 * @param secret Mot de passe ou clé saisi.
 * @returns Le texte clair, de taille multiple de `SECRET_BLOCK`.
 */
export function encodeSecret(secret: string): string {
	const envelope: SecretEnvelope = { version: 1, secret }
	const json = JSON.stringify(envelope)
	const bytes = new TextEncoder().encode(json).length
	const size = Math.max(1, Math.ceil(bytes / SECRET_BLOCK)) * SECRET_BLOCK

	// Espaces ASCII : un octet chacun, ignorés par JSON.parse.
	return json + ' '.repeat(size - bytes)
}

/**
 * Secret contenu dans un texte déchiffré ; un texte qui n'est pas une
 * enveloppe (dépôt fait hors de cet écran) est rendu tel quel.
 *
 * @param text Texte clair déchiffré.
 * @returns Le secret.
 */
export function decodeSecret(text: string): string {
	try {
		const parsed: unknown = JSON.parse(text)
		if (typeof parsed === 'object' && parsed !== null && typeof (parsed as Partial<SecretEnvelope>).secret === 'string') {
			return (parsed as SecretEnvelope).secret
		}
	} catch {
		// Pas du JSON : texte brut.
	}

	return text
}
