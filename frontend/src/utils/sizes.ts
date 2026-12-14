/**
 * Tailles de fichier lisibles (ged-chiffree-3) : unités binaires françaises
 * (o, Kio, Mio, Gio), comme dans la maquette 11 de 15.01 (« 38,2 Mio »).
 */

/** Unités binaires, de l'octet au gibioctet. */
const UNITS = ['o', 'Kio', 'Mio', 'Gio'] as const

/**
 * Taille lisible d'un fichier.
 *
 * @param bytes Taille en octets.
 * @param locale Langue d'affichage (séparateur décimal).
 * @returns La taille avec une décimale au plus, puis l'unité.
 */
export function formatSize(bytes: number, locale: string): string {
	let value = bytes
	let unit = 0
	while (value >= 1024 && unit < UNITS.length - 1) {
		value /= 1024
		unit++
	}
	const digits = unit === 0 || value >= 100 ? 0 : 1

	return `${value.toLocaleString(locale, { maximumFractionDigits: digits })} ${UNITS[unit]}`
}
