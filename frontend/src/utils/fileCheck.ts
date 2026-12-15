/**
 * Contrôle d'un fichier avant chiffrement (ged-chiffree-7, 13.08) : le serveur
 * ne voit jamais le clair, le navigateur vérifie donc lui-même le fichier.
 *
 * - vrai type reconnu sur les premiers octets (magic bytes), jamais sur le type
 *   annoncé par le système ni sur la seule extension ;
 * - extension qui contredit le type reconnu : refus ;
 * - exécutables et charges (PE, ELF, Mach-O, MSI, scripts, JAR, raccourcis) :
 *   refusés, sauf si l'organisation les accepte (confirmation et étiquette) ;
 * - taille du clair bornée par la politique de dépôt.
 *
 * Pas d'antivirus : ni sur le serveur (il verrait le clair), ni en WebAssembly
 * (poids des signatures). Le serveur revérifie le type déclaré et l'indicateur.
 */

/** Politique de dépôt communiquée par l'API avec la liste des documents. */
export interface UploadPolicy {
	max_file_size: number
	allowed_types: string[]
	allow_executables: boolean
}

/** Raison d'un refus, partagée avec l'audit du serveur. */
export type RejectionReason = 'too_large' | 'type_not_allowed' | 'extension_mismatch' | 'executable'

/** Résultat du contrôle d'un fichier. */
export interface FileCheck {
	/** Type réel reconnu, envoyé comme type du document. */
	type: string
	/** Vrai pour un exécutable ou une charge. */
	executable: boolean
	/** Raison du refus, ou null si le fichier est accepté. */
	rejection: RejectionReason | null
}

/** Octets lus en tête de fichier : signatures et repérage du texte. */
export const HEAD_SIZE = 4096

/** Extensions d'exécutables et de scripts. */
const EXECUTABLE_EXTENSIONS = new Set([
	'exe', 'dll', 'scr', 'sys', 'com', 'cpl', 'msi', 'msp', 'bat', 'cmd', 'ps1', 'psm1', 'vbs', 'vbe',
	'js', 'jse', 'wsf', 'wsh', 'hta', 'sh', 'bash', 'jar', 'lnk', 'elf', 'so', 'dylib', 'app', 'apk',
])

/** Types attendus pour les extensions connues ; les autres ne contredisent rien. */
const EXTENSION_TYPES: Record<string, string[]> = {
	png: ['image/png'],
	jpg: ['image/jpeg'],
	jpeg: ['image/jpeg'],
	gif: ['image/gif'],
	webp: ['image/webp'],
	pdf: ['application/pdf'],
	zip: ['application/zip'],
	gz: ['application/gzip'],
	tgz: ['application/gzip'],
	pcap: ['application/vnd.tcpdump.pcap'],
	pcapng: ['application/octet-stream'],
	txt: ['text/plain'],
	log: ['text/plain'],
	csv: ['text/csv', 'text/plain'],
}

/**
 * Extension d'un nom de fichier, en minuscules (chaîne vide sans extension).
 *
 * @param name Nom du fichier.
 * @returns L'extension, sans le point.
 */
export function extensionOf(name: string): string {
	const dot = name.lastIndexOf('.')
	return dot <= 0 ? '' : name.slice(dot + 1).toLowerCase()
}

/**
 * Vrai si les octets attendus figurent à la position donnée.
 *
 * @param head Premiers octets du fichier.
 * @param bytes Octets attendus.
 * @param offset Position dans l'en-tête.
 * @returns Vrai s'ils y figurent.
 */
function starts(head: Uint8Array, bytes: number[], offset = 0): boolean {
	return head.length >= offset + bytes.length && bytes.every((byte, index) => head[offset + index] === byte)
}

/**
 * Vrai si l'en-tête ressemble à du texte : UTF-8 valide (une coupure en fin
 * d'en-tête est tolérée), sans octet nul ni caractère de contrôle binaire.
 *
 * @param head Premiers octets du fichier.
 * @returns Vrai pour un texte.
 */
function looksLikeText(head: Uint8Array): boolean {
	for (const byte of head) {
		// Tabulation, saut de ligne, saut de page, retour chariot et échappement admis.
		if (byte < 0x20 && ![0x09, 0x0a, 0x0c, 0x0d, 0x1b].includes(byte)) {
			return false
		}
	}
	try {
		// Un caractère multioctet coupé en fin d'en-tête ne compte pas comme invalide.
		new TextDecoder('utf-8', { fatal: true }).decode(head.subarray(0, Math.max(0, head.length - 3)))
		return true
	} catch {
		return false
	}
}

/**
 * Reconnaît le vrai type d'un fichier et repère les exécutables.
 *
 * @param head Premiers octets du fichier (HEAD_SIZE au plus).
 * @param name Nom du fichier, pour les formats que seule l'extension distingue
 *   (MSI parmi les fichiers OLE, JAR parmi les ZIP, scripts sans `#!`).
 * @returns Le type reconnu et l'indicateur d'exécutable.
 */
export function detectType(head: Uint8Array, name: string): { type: string, executable: boolean } {
	const byExtension = EXECUTABLE_EXTENSIONS.has(extensionOf(name))

	// Exécutables : PE (MZ), ELF, Mach-O (32/64 bits, deux boutismes, binaire universel).
	const binaries = [[0x4d, 0x5a], [0x7f, 0x45, 0x4c, 0x46], [0xfe, 0xed, 0xfa, 0xce], [0xfe, 0xed, 0xfa, 0xcf], [0xce, 0xfa, 0xed, 0xfe], [0xcf, 0xfa, 0xed, 0xfe], [0xca, 0xfe, 0xba, 0xbe]]
	// Raccourci Windows : taille d'en-tête 0x4C puis début de l'identifiant de classe.
	const shortcut = [0x4c, 0x00, 0x00, 0x00, 0x01, 0x14, 0x02, 0x00]
	if (binaries.some((magic) => starts(head, magic)) || starts(head, shortcut)) {
		return { type: 'application/octet-stream', executable: true }
	}
	// Script à interpréteur (`#!`).
	if (starts(head, [0x23, 0x21])) {
		return { type: 'text/plain', executable: true }
	}

	return { type: sniffData(head, name), executable: byExtension }
}

/**
 * Type d'un fichier de données, d'après sa signature, ou texte.
 *
 * @param head Premiers octets du fichier.
 * @param name Nom du fichier (CSV parmi les textes).
 * @returns Le type reconnu, `application/octet-stream` à défaut.
 */
function sniffData(head: Uint8Array, name: string): string {
	const signatures: [string, number[][], number?][] = [
		['image/png', [[0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]]],
		['image/jpeg', [[0xff, 0xd8, 0xff]]],
		['application/pdf', [[0x25, 0x50, 0x44, 0x46, 0x2d]]],
		['application/zip', [[0x50, 0x4b, 0x03, 0x04], [0x50, 0x4b, 0x05, 0x06], [0x50, 0x4b, 0x07, 0x08]]],
		['application/gzip', [[0x1f, 0x8b]]],
		// Captures libpcap, en micro et nanosecondes, dans les deux boutismes.
		['application/vnd.tcpdump.pcap', [[0xd4, 0xc3, 0xb2, 0xa1], [0xa1, 0xb2, 0xc3, 0xd4], [0x4d, 0x3c, 0xb2, 0xa1], [0xa1, 0xb2, 0x3c, 0x4d]]],
		// Captures pcapng et conteneurs OLE (MSI, bureautique ancienne) : type générique.
		['application/octet-stream', [[0x0a, 0x0d, 0x0d, 0x0a], [0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1]]],
	]
	for (const [type, magics] of signatures) {
		if (magics.some((magic) => starts(head, magic))) {
			return type
		}
	}
	if (starts(head, [0x47, 0x49, 0x46, 0x38]) && (head[4] === 0x37 || head[4] === 0x39) && head[5] === 0x61) {
		return 'image/gif'
	}
	if (starts(head, [0x52, 0x49, 0x46, 0x46]) && starts(head, [0x57, 0x45, 0x42, 0x50], 8)) {
		return 'image/webp'
	}
	if (looksLikeText(head)) {
		return extensionOf(name) === 'csv' ? 'text/csv' : 'text/plain'
	}

	return 'application/octet-stream'
}

/**
 * Contrôle complet d'un fichier selon la politique de dépôt.
 *
 * @param file Fichier choisi.
 * @param policy Politique de dépôt de l'instance et de l'organisation.
 * @returns Le type reconnu, l'indicateur d'exécutable et la raison d'un refus.
 */
export async function checkFile(file: Blob & { name: string }, policy: UploadPolicy): Promise<FileCheck> {
	const head = new Uint8Array(await file.slice(0, HEAD_SIZE).arrayBuffer())
	const { type, executable } = detectType(head, file.name)
	const expected = EXTENSION_TYPES[extensionOf(file.name)]

	let rejection: RejectionReason | null = null
	if (file.size > policy.max_file_size) {
		rejection = 'too_large'
	} else if (executable && !policy.allow_executables) {
		rejection = 'executable'
	} else if (!executable && expected !== undefined && !expected.includes(type)) {
		rejection = 'extension_mismatch'
	} else if (!policy.allowed_types.includes(type)) {
		rejection = 'type_not_allowed'
	}

	return { type, executable, rejection }
}
