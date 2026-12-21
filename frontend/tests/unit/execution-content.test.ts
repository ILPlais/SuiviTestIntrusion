/**
 * Contenu d'une exécution d'outil et sa coloration (deroulement-6) :
 * enveloppe complétée par blocs, texte brut d'un fichier importé, troncature
 * sans couper un caractère, coloration PrismJS limitée à des `span` et texte
 * hostile échappé.
 */
import { describe, expect, it } from 'vitest'
import { highlightToHtml } from '../../src/render/highlight'
import { CONTENT_BLOCK, decodeContent, encodeContent, truncateUtf8 } from '../../src/utils/executionContent'

describe('executionContent', () => {
	it('enveloppe la commande et la sortie par blocs, et les relit', () => {
		const plain = encodeContent({ command: 'nmap -sV 203.0.113.10', output: 'PORT   STATE SERVICE\n22/tcp open  ssh' })

		expect(new TextEncoder().encode(plain).length % CONTENT_BLOCK).toBe(0)
		expect(decodeContent(plain)).toEqual({ command: 'nmap -sV 203.0.113.10', output: 'PORT   STATE SERVICE\n22/tcp open  ssh' })
		expect(decodeContent(encodeContent({ command: '', output: 'sortie' })).command).toBeNull()
	})

	it('lit un fichier importé comme la sortie elle-même', () => {
		expect(decodeContent('<?xml version="1.0"?><nmaprun/>')).toEqual({ command: null, output: '<?xml version="1.0"?><nmaprun/>' })
		expect(decodeContent('{"version":2,"secret":"x"}').command).toBeNull()
	})

	it('tronque une sortie volumineuse sans couper un caractère', () => {
		expect(truncateUtf8('abc', 10)).toEqual({ text: 'abc', truncated: false })
		// « é » occupe deux octets : la coupure recule avant lui.
		expect(truncateUtf8('aé', 2)).toEqual({ text: 'a', truncated: true })
		expect(truncateUtf8('€€', 4)).toEqual({ text: '€', truncated: true })
	})
})

describe('highlight', () => {
	it('colore les langages du CDC par des span seulement', () => {
		const html = highlightToHtml('echo "$HOME" # commentaire', 'bash')

		expect(html).toContain('<span class="token')
		expect(html).toContain('token comment')
		for (const language of ['shell', 'powershell', 'python', 'php', 'javascript', 'sql', 'json', 'xml', 'yaml', 'markup', 'http', 'diff', 'ini']) {
			expect(highlightToHtml('x = 1', language)).not.toContain('<script')
		}
	})

	it('échappe une sortie hostile, colorée ou brute', () => {
		const hostile = '<img src=x onerror=alert(1)><script>alert(2)</script>'
		for (const language of [null, 'markup', 'bash', 'inconnu']) {
			const container = new DOMParser().parseFromString(highlightToHtml(hostile, language), 'text/html').body

			expect(container.querySelector('img, script')).toBeNull()
			expect(container.textContent).toBe(hostile)
		}
	})
})
