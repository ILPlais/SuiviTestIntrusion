/**
 * Diagramme du réseau (engagement-6, 11.07) : génération initiale d'une source
 * Mermaid tirée des machines du périmètre, aux libellés échappés pour qu'une
 * saisie hostile ne sorte pas de son nœud ; éditeur de la source, ouvert à la
 * demande sous le diagramme.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchNetworkDiagram, saveNetworkDiagram } from '../../src/api/diagram'
import type { ScopeObject } from '../../src/api/scope'
import NetworkDiagram from '../../src/components/NetworkDiagram.vue'
import { i18n } from '../../src/i18n'
import { escapeMermaidLabel, generateNetworkDiagram } from '../../src/utils/networkDiagram'

vi.mock('../../src/api/diagram', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/diagram')>(),
	fetchNetworkDiagram: vi.fn(),
	saveNetworkDiagram: vi.fn(),
}))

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

describe('NetworkDiagram', () => {
	/** Source enregistrée au départ. */
	const SAVED = 'flowchart TB\n\ta --> b'

	/**
	 * Monte le composant, une fois le diagramme chargé ; le rendu de Mermaid est remplacé.
	 *
	 * @returns Le composant monté.
	 */
	async function mountDiagram() {
		const wrapper = mount(NetworkDiagram, {
			props: { testId: 'T', objects: [object({ id: 'H1', type: 'host', label: 'srv-web01' })] },
			global: { plugins: [i18n], stubs: { MermaidView: true } },
		})
		await flushPromises()

		return wrapper
	}

	/**
	 * Clique sur le bouton qui porte ce libellé.
	 *
	 * @param wrapper Composant monté.
	 * @param key Clé du libellé.
	 */
	async function press(wrapper: Awaited<ReturnType<typeof mountDiagram>>, key: string): Promise<void> {
		await wrapper.findAll('button').find((button) => button.text().includes(i18n.global.t(key)))?.trigger('click')
	}

	beforeEach(() => {
		vi.mocked(fetchNetworkDiagram).mockReset().mockResolvedValue({ source: SAVED, can_manage: true })
		vi.mocked(saveNetworkDiagram).mockReset()
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('ouvre la source à la demande et referme l\'éditeur après l\'enregistrement', async () => {
		const edited = `${SAVED}\n\tb --> c`
		vi.mocked(saveNetworkDiagram).mockResolvedValue({ source: edited, can_manage: true })
		const wrapper = await mountDiagram()
		expect(wrapper.find('form').exists()).toBe(false)

		await press(wrapper, 'diagram.edit')
		await wrapper.get('textarea').setValue(edited)
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(saveNetworkDiagram).toHaveBeenCalledWith('T', edited)
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.get('[role="status"]').text()).toBe(i18n.global.t('common.saved'))
	})

	it('demande confirmation avant d\'abandonner une source modifiée', async () => {
		const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true)
		vi.stubGlobal('confirm', confirm)
		const wrapper = await mountDiagram()
		await press(wrapper, 'diagram.edit')
		await wrapper.get('textarea').setValue('flowchart LR')

		// Refus : la saisie reste.
		await press(wrapper, 'common.cancel')
		expect(wrapper.get('textarea').element.value).toBe('flowchart LR')

		// Accord : l'éditeur se ferme, et se rouvre sur la source enregistrée.
		await press(wrapper, 'common.cancel')
		expect(wrapper.find('form').exists()).toBe(false)
		await press(wrapper, 'diagram.edit')
		expect(wrapper.get('textarea').element.value).toBe(SAVED)
		expect(confirm).toHaveBeenCalledTimes(2)
	})

	it('garde l\'éditeur ouvert, avec la saisie, quand l\'enregistrement échoue', async () => {
		vi.mocked(saveNetworkDiagram).mockRejectedValue(new Error('réseau'))
		const wrapper = await mountDiagram()
		await press(wrapper, 'diagram.edit')
		await wrapper.get('textarea').setValue('flowchart LR')
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(wrapper.get('textarea').element.value).toBe('flowchart LR')
		expect(wrapper.get('form [role="alert"]').text()).toBe(i18n.global.t('auth.unexpected'))
	})

	it('propose de générer ou de saisir la source sans diagramme, et rien à un lecteur', async () => {
		vi.mocked(fetchNetworkDiagram).mockResolvedValue({ source: null, can_manage: true })
		const manager = await mountDiagram()
		await press(manager, 'diagram.generate')
		expect(manager.get('textarea').element.value).toContain('srv-web01')

		vi.mocked(fetchNetworkDiagram).mockResolvedValue({ source: null, can_manage: false })
		const reader = await mountDiagram()
		expect(reader.find('button').exists()).toBe(false)
		expect(reader.text()).toContain(i18n.global.t('diagram.empty'))
	})
})
