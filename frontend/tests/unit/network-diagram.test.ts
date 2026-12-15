/**
 * Génération initiale du diagramme du réseau (engagement-6, 11.07) : une
 * source Mermaid tirée des machines du périmètre, aux libellés échappés pour
 * qu'une saisie hostile ne sorte pas de son nœud.
 */
import { describe, expect, it } from 'vitest'
import type { ScopeObject } from '../../src/api/scope'
import { escapeMermaidLabel, generateNetworkDiagram } from '../../src/utils/networkDiagram'

/** Textes du diagramme employés par les tests. */
const LABELS = { comment: 'Généré depuis le périmètre', internet: 'Internet', excluded: 'exclu' }

/**
 * Objet du périmètre minimal pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Un objet du périmètre complet.
 */
function object(fields: Partial<ScopeObject> & Pick<ScopeObject, 'id' | 'type' | 'label'>): ScopeObject {
	return {
		test_id: 'T',
		parent_id: null,
		included: true,
		comment: null,
		constraints: null,
		created_at: '2026-12-01T08:00:00Z',
		updated_at: '2026-12-01T08:00:00Z',
		can_manage: true,
		...fields,
	}
}

describe('escapeMermaidLabel', () => {
	it('échappe # en premier, puis guillemets, chevrons, accent grave et fins de ligne', () => {
		expect(escapeMermaidLabel('a#b"c<d>e`f\ng')).toBe('a#35;b#quot;c#lt;d#gt;e#96;f g')
	})

	it('neutralise une directive Mermaid, fermée ou non', () => {
		expect(escapeMermaidLabel("%%{init: {'theme':'forest'}}%%")).toBe("#37;#37;#123;init: #123;'theme':'forest'#125;#125;#37;#37;")
		expect(escapeMermaidLabel('srv%%{x')).toBe('srv#37;#37;#123;x')
	})

	it('laisse intact un texte ordinaire', () => {
		expect(escapeMermaidLabel('srv-web01 (DMZ) · 10.0.0.1/24')).toBe('srv-web01 (DMZ) · 10.0.0.1/24')
	})
})

describe('generateNetworkDiagram', () => {
	it('relie chaque machine à Internet, avec son adresse et ses services triés par port', () => {
		const source = generateNetworkDiagram([
			object({ id: 'H1', type: 'host', label: 'srv-web01', host: { address: '203.0.113.10', hostname: 'srv-web01', operating_system: null } }),
			object({ id: 'S2', type: 'service', label: '443/tcp https', parent_id: 'H1', service: { protocol: 'tcp', port: 443, name: 'https', version: null } }),
			object({ id: 'S1', type: 'service', label: '22/tcp', parent_id: 'H1', service: { protocol: 'tcp', port: 22, name: null, version: null } }),
			object({ id: 'A1', type: 'account', label: 'admin', parent_id: 'H1', account: { username: 'admin', role_description: null } }),
		], LABELS)

		expect(source.split('\n')).toEqual([
			'%% Généré depuis le périmètre',
			'flowchart TB',
			'\tinternet(("Internet"))',
			'\th1["srv-web01<br/>203.0.113.10<br/>22/tcp · 443/tcp https"]',
			'\tinternet --- h1',
			'\tclassDef excluded stroke-dasharray: 5 5',
			'',
		])
	})

	it('marque une machine exclue d\'un trait pointillé et d\'une mention', () => {
		const source = generateNetworkDiagram([
			object({ id: 'H1', type: 'host', label: '10.0.0.0/24', included: false, host: { address: '10.0.0.0/24', hostname: null, operating_system: null } }),
		], LABELS)

		expect(source).toContain('\th1["10.0.0.0/24 (exclu)"]:::excluded')
		expect(source).toContain('\tinternet -.- h1')
	})

	it('numérote les nœuds dans l\'ordre alphabétique des machines', () => {
		const source = generateNetworkDiagram([
			object({ id: 'H2', type: 'host', label: 'srv-mail01', host: { address: '203.0.113.20', hostname: null, operating_system: null } }),
			object({ id: 'H1', type: 'host', label: 'srv-api01', host: { address: '203.0.113.11', hostname: null, operating_system: null } }),
		], LABELS)

		expect(source).toContain('h1["srv-api01<br/>203.0.113.11"]')
		expect(source).toContain('h2["srv-mail01<br/>203.0.113.20"]')
	})

	it('garde une saisie hostile dans son libellé', () => {
		const source = generateNetworkDiagram([
			object({
				id: 'H1',
				type: 'host',
				label: '"]\nclick h1 call alert(1)\nh9["<img src=x onerror=alert(1)>',
				host: { address: '203.0.113.10', hostname: null, operating_system: null },
			}),
		], LABELS)
		const node = source.split('\n').find((line) => line.startsWith('\th1['))

		expect(source).not.toContain('<img')
		expect(source).not.toMatch(/^\s*click /m)
		// Un seul libellé entre guillemets : rien ne ferme le nœud avant la fin de ligne.
		expect(node?.match(/"/g)).toHaveLength(2)
		expect(node?.endsWith('"]')).toBe(true)
	})

	it('ne laisse aucune directive dans la source générée depuis un nom hostile', () => {
		const source = generateNetworkDiagram([
			object({ id: 'H1', type: 'host', label: "%%{init: {'themeCSS': '.node{display:none}'}}%%", host: { address: '203.0.113.10', hostname: null, operating_system: null } }),
			object({ id: 'H2', type: 'host', label: 'srv%%{x', host: { address: '203.0.113.11', hostname: null, operating_system: null } }),
		], LABELS)

		expect(source).not.toContain('%%{')
		expect(source.split('\n').filter((line) => line.startsWith('\th')).every((line) => line.endsWith('"]'))).toBe(true)
		expect(source).toContain('internet --- h2')
	})

	it('signale un service exclu dans le nœud de sa machine', () => {
		const source = generateNetworkDiagram([
			object({ id: 'H1', type: 'host', label: 'srv-web01', host: { address: '203.0.113.10', hostname: 'srv-web01', operating_system: null } }),
			object({ id: 'S1', type: 'service', label: '22/tcp ssh', parent_id: 'H1', included: false, service: { protocol: 'tcp', port: 22, name: 'ssh', version: null } }),
			object({ id: 'S2', type: 'service', label: '443/tcp https', parent_id: 'H1', service: { protocol: 'tcp', port: 443, name: 'https', version: null } }),
		], LABELS)

		expect(source).toContain('22/tcp ssh (exclu) · 443/tcp https')
	})

	it('produit un diagramme réduit à Internet sans machine déclarée', () => {
		const source = generateNetworkDiagram([], LABELS)

		expect(source).toContain('internet(("Internet"))')
		expect(source).not.toContain('h1')
	})
})
