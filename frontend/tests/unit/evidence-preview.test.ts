/**
 * Aperçu des preuves déchiffrées (ged-chiffree-4, 13.04) : images reconnues à
 * leur signature, texte limité, tout le reste en téléchargement.
 */
import { describe, expect, it } from 'vitest'
import { isTextType, previewOf, sniffImage, TEXT_PREVIEW_LIMIT } from '../../src/utils/evidencePreview'

/** Signatures des quatre formats d'image affichables. */
const SIGNATURES: Record<string, number[]> = {
	'image/png': [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0, 0, 0],
	'image/jpeg': [0xff, 0xd8, 0xff, 0xe0, 0, 0, 0, 0, 0, 0, 0, 0],
	'image/gif': [0x47, 0x49, 0x46, 0x38, 0x39, 0x61, 0, 0, 0, 0, 0, 0],
	'image/webp': [0x52, 0x49, 0x46, 0x46, 1, 2, 3, 4, 0x57, 0x45, 0x42, 0x50],
}

describe('sniffImage', () => {
	it('reconnaît PNG, JPEG, GIF et WebP à leur signature', () => {
		for (const [type, bytes] of Object.entries(SIGNATURES)) {
			expect(sniffImage(new Uint8Array(bytes))).toBe(type)
		}
	})

	it('ne reconnaît ni le SVG ni le PDF', () => {
		expect(sniffImage(new TextEncoder().encode('<svg xmlns="http://www.w3.org/2000/svg">'))).toBeNull()
		expect(sniffImage(new TextEncoder().encode('%PDF-1.7 ....'))).toBeNull()
	})
})

describe('isTextType', () => {
	it('accepte le texte et le JSON, refuse HTML et XML', () => {
		expect(isTextType('text/plain; charset=utf-8')).toBe(true)
		expect(isTextType('text/csv')).toBe(true)
		expect(isTextType('application/json')).toBe(true)
		expect(isTextType('text/html')).toBe(false)
		expect(isTextType('text/xml')).toBe(false)
		expect(isTextType('image/svg+xml')).toBe(false)
	})
})

describe('previewOf', () => {
	it('affiche une image d\'après sa signature, même déclarée autrement', async () => {
		const png = new Blob([new Uint8Array(SIGNATURES['image/png'])])

		expect(await previewOf(png, 'application/pdf')).toEqual({ kind: 'image', type: 'image/png' })
	})

	it('n\'affiche pas un SVG déclaré image/png', async () => {
		const svg = new Blob(['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'])

		expect(await previewOf(svg, 'image/png')).toEqual({ kind: 'none' })
	})

	it('affiche le texte, tronqué au-delà de la limite', async () => {
		expect(await previewOf(new Blob(['uid=33(www-data)']), 'text/plain')).toEqual({ kind: 'text', text: 'uid=33(www-data)', truncated: false })

		const long = await previewOf(new Blob(['a'.repeat(TEXT_PREVIEW_LIMIT + 10)]), 'text/plain')
		expect(long).toMatchObject({ kind: 'text', truncated: true })
		expect(long.kind === 'text' && long.text.length).toBe(TEXT_PREVIEW_LIMIT)
	})

	it('propose le seul téléchargement pour un HTML', async () => {
		expect(await previewOf(new Blob(['<p>bonjour</p>']), 'text/html')).toEqual({ kind: 'none' })
	})
})
