/**
 * Contrôle des fichiers avant chiffrement (ged-chiffree-7, 13.08) : vrai type
 * reconnu aux magic bytes, exécutables et scripts repérés, extension
 * contradictoire, taille et liste des types de la politique de dépôt.
 */
import { describe, expect, it } from 'vitest'
import { checkFile, detectType, extensionOf, type UploadPolicy } from '../../src/utils/fileCheck'

/** Politique par défaut de l'instance (11.11). */
const POLICY: UploadPolicy = {
	max_file_size: 100 * 1024 * 1024,
	allowed_types: ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'application/pdf', 'text/plain', 'text/csv', 'application/zip', 'application/gzip', 'application/vnd.tcpdump.pcap', 'application/octet-stream'],
	allow_executables: false,
}

/**
 * Fichier de test à partir d'octets.
 *
 * @param bytes Contenu.
 * @param name Nom du fichier.
 * @param type Type annoncé par le système (ignoré par le contrôle).
 * @returns Le fichier.
 */
function fileOf(bytes: number[] | string, name: string, type = ''): File {
	const content = typeof bytes === 'string' ? new TextEncoder().encode(bytes) : new Uint8Array(bytes)
	return new File([content], name, { type })
}

describe('detectType', () => {
	it('reconnaît les formats de données à leur signature', () => {
		const cases: [number[], string][] = [
			[[0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a], 'image/png'],
			[[0xff, 0xd8, 0xff, 0xe0], 'image/jpeg'],
			[[0x47, 0x49, 0x46, 0x38, 0x39, 0x61], 'image/gif'],
			[[0x52, 0x49, 0x46, 0x46, 1, 2, 3, 4, 0x57, 0x45, 0x42, 0x50], 'image/webp'],
			[[0x25, 0x50, 0x44, 0x46, 0x2d, 0x31], 'application/pdf'],
			[[0x50, 0x4b, 0x03, 0x04], 'application/zip'],
			[[0x1f, 0x8b, 0x08], 'application/gzip'],
			[[0xd4, 0xc3, 0xb2, 0xa1], 'application/vnd.tcpdump.pcap'],
			[[0x0a, 0x0d, 0x0d, 0x0a], 'application/octet-stream'],
		]
		for (const [bytes, type] of cases) {
			expect(detectType(new Uint8Array(bytes), 'fichier.bin')).toEqual({ type, executable: false })
		}
	})

	it('reconnaît le texte et le CSV, mais pas un binaire', () => {
		expect(detectType(new TextEncoder().encode('ligne 1\nligne 2 é\n'), 'journal.log').type).toBe('text/plain')
		expect(detectType(new TextEncoder().encode('a;b\n1;2\n'), 'export.csv').type).toBe('text/csv')
		expect(detectType(new Uint8Array([0x00, 0x01, 0x02, 0x03]), 'inconnu').type).toBe('application/octet-stream')
	})

	it('repère les exécutables à leur signature, quel que soit le nom', () => {
		const binaries = [[0x4d, 0x5a, 0x90, 0x00], [0x7f, 0x45, 0x4c, 0x46], [0xcf, 0xfa, 0xed, 0xfe], [0xca, 0xfe, 0xba, 0xbe], [0x4c, 0x00, 0x00, 0x00, 0x01, 0x14, 0x02, 0x00]]
		for (const bytes of binaries) {
			expect(detectType(new Uint8Array(bytes), 'image.png').executable).toBe(true)
		}
		expect(detectType(new TextEncoder().encode('#!/bin/sh\nid\n'), 'notes.txt')).toEqual({ type: 'text/plain', executable: true })
	})

	it('repère les scripts et paquets à leur extension', () => {
		expect(detectType(new TextEncoder().encode('Write-Host 1'), 'charge.ps1').executable).toBe(true)
		expect(detectType(new Uint8Array([0x50, 0x4b, 0x03, 0x04]), 'outil.jar')).toEqual({ type: 'application/zip', executable: true })
		expect(detectType(new Uint8Array([0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1]), 'setup.msi').executable).toBe(true)
	})

	it('lit l\'extension en minuscules', () => {
		expect(extensionOf('Capture.PNG')).toBe('png')
		expect(extensionOf('.bashrc')).toBe('')
		expect(extensionOf('sans-extension')).toBe('')
	})
})

describe('checkFile', () => {
	it('accepte un fichier conforme et ignore le type annoncé', async () => {
		const check = await checkFile(fileOf([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a], 'capture.png', 'text/html'), POLICY)
		expect(check).toEqual({ type: 'image/png', executable: false, rejection: null })
	})

	it('refuse une extension qui contredit le contenu', async () => {
		const check = await checkFile(fileOf('%PDF-1.7', 'capture.png', 'image/png'), POLICY)
		expect(check.rejection).toBe('extension_mismatch')
		expect(check.type).toBe('application/pdf')
	})

	it('refuse un exécutable, même déguisé, sauf si l\'organisation l\'accepte', async () => {
		const disguised = fileOf([0x4d, 0x5a, 0x90, 0x00], 'capture.png', 'image/png')
		expect((await checkFile(disguised, POLICY)).rejection).toBe('executable')

		const allowed = await checkFile(disguised, { ...POLICY, allow_executables: true })
		expect(allowed).toEqual({ type: 'application/octet-stream', executable: true, rejection: null })
	})

	it('refuse un type hors de la liste et un fichier trop gros', async () => {
		const strict = { ...POLICY, allowed_types: ['image/png'] }
		expect((await checkFile(fileOf('texte', 'notes.txt'), strict)).rejection).toBe('type_not_allowed')
		expect((await checkFile(fileOf('texte', 'notes.txt'), { ...POLICY, max_file_size: 2 })).rejection).toBe('too_large')
	})
})
