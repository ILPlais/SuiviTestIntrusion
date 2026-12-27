/**
 * Écran d'import Nmap XML (deroulement-7) : aperçu du fichier (métadonnées,
 * machines rapprochées, hôtes inconnus, valeurs hostiles affichées comme du
 * texte), exécution importée avec le fichier pour contenu, services validés,
 * machine exclue signalée, fichier trop volumineux ou hostile refusé.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
	createExecution,
	createService,
	reportExcludedTargets,
	saveImportedFile,
	type ToolExecution,
} from '../../src/api/executions'
import type { Phase } from '../../src/api/penetrationTests'
import type { ScopeObject } from '../../src/api/scope'
import { fetchLinkCandidates } from '../../src/api/tasks'
import NmapImport from '../../src/components/NmapImport.vue'
import { i18n } from '../../src/i18n'
import fr from '../../src/i18n/locales/fr.json'

vi.mock('../../src/api/executions', () => ({
	createExecution: vi.fn(),
	createService: vi.fn().mockResolvedValue(undefined),
	createTool: vi.fn(),
	deleteExecution: vi.fn().mockResolvedValue(undefined),
	reportExcludedTargets: vi.fn().mockResolvedValue(1),
	saveImportedFile: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('../../src/api/tasks', async (importOriginal) => ({
	...await importOriginal<typeof import('../../src/api/tasks')>(),
	fetchLinkCandidates: vi.fn(),
}))

const PHASES: Phase[] = [{ id: 'P1', code: 'reconnaissance', name: null, position: 1, active: true }]

const SCAN = `<?xml version="1.0"?><!DOCTYPE nmaprun>
<nmaprun args="nmap -sV 203.0.113.0/24" start="1766307600" version="7.95">
<host><status state="up"/><address addr="203.0.113.10" addrtype="ipv4"/>
<ports><port protocol="tcp" portid="22"><state state="open"/><service name="ssh" product="OpenSSH"/></port>
<port protocol="tcp" portid="80"><state state="open"/><service name="http"/></port></ports></host>
<host><status state="up"/><address addr="203.0.113.66" addrtype="ipv4"/></host>
<host><status state="up"/><address addr="203.0.113.99" addrtype="ipv4"/><hostnames><hostname name="&lt;img src=x onerror=alert(1)&gt;"/></hostnames></host>
<runstats><finished time="1766307660"/></runstats></nmaprun>`

/**
 * Machine du périmètre pour les tests.
 *
 * @param id Identifiant.
 * @param address Adresse.
 * @param included Incluse dans le périmètre.
 * @returns La machine.
 */
function host(id: string, address: string, included = true): ScopeObject {
	return {
		id, test_id: 'T', type: 'host', parent_id: null, label: address, included, comment: null, constraints: null,
		host: { address, hostname: null, operating_system: null }, created_at: '', updated_at: '', can_manage: true,
	}
}

/**
 * Monte l'import et y choisit un fichier.
 *
 * @param content Contenu du fichier.
 * @param maxSize Taille maximale admise.
 * @returns Le composant monté.
 */
async function mountWithFile(content: string, maxSize = 1024 * 1024) {
	const wrapper = mount(NmapImport, {
		props: {
			testId: 'T',
			tools: [{ id: 'O1', name: 'Nmap', url: null, command_language: 'bash', output_language: null, last_version: null }],
			phases: PHASES,
			filter: { task_id: 'K' },
			defaultPhaseId: 'P1',
			maxSize,
			idPrefix: 'nmap',
		},
		global: { plugins: [i18n] },
	})
	const input = wrapper.get('input[type="file"]')
	Object.defineProperty(input.element, 'files', { value: [new File([content], 'scan.xml', { type: 'text/xml' })] })
	await input.trigger('change')
	await flushPromises()

	return wrapper
}

describe('NmapImport', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		vi.mocked(fetchLinkCandidates).mockResolvedValue({ objectives: [], scopeObjects: [host('H1', '203.0.113.10'), host('H2', '203.0.113.66', false)], vulnerabilities: [] })
		vi.mocked(createExecution).mockResolvedValue({ id: 'E1', reference: 'X-001' } as ToolExecution)
	})

	it('montre l’aperçu, valeurs hostiles comprises, comme du texte', async () => {
		const wrapper = await mountWithFile(SCAN)

		expect(wrapper.text()).toContain('nmap -sV 203.0.113.0/24')
		expect(wrapper.text()).toContain('Machines du périmètre rapprochées (2)')
		expect(wrapper.text()).toContain('exclues du périmètre (203.0.113.66)')
		expect(wrapper.text()).toContain('203.0.113.99 (<img src=x onerror=alert(1)>)')
		expect(wrapper.find('img').exists()).toBe(false)
		expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(2)
	})

	it('dit pour chaque hôte les services proposés et ce qui en sera fait', async () => {
		const wrapper = await mountWithFile(SCAN)
		const cells = wrapper.findAll('tbody tr').map((row) => row.findAll('td').map((cell) => cell.text()))

		expect(cells.map((row) => row[2])).toEqual([fr.nmap.decisions.target, fr.nmap.decisions.reported, fr.nmap.decisions.ignored])
		expect(cells[0]?.[1]).toContain('22/tcp ssh OpenSSH')
		// Sans version reconnue, le libellé s'arrête au nom du service.
		expect(wrapper.findAll('tbody label')[1]!.text()).toBe('80/tcp http')
		expect(cells[1]?.[1]).toBe(fr.nmap.noNewService)
	})

	it('importe le fichier, crée les services validés et signale la machine exclue', async () => {
		const wrapper = await mountWithFile(SCAN)
		// Le testeur décoche le port 80.
		await wrapper.findAll('input[type="checkbox"]')[1]!.setValue(false)
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(createExecution).toHaveBeenCalledWith('T', expect.objectContaining({
			tool_id: 'O1',
			tool_version: '7.95',
			started_at: '2025-12-21T09:00:00.000Z',
			ended_at: '2025-12-21T09:01:00.000Z',
			origin: 'import',
			import_format: 'nmap_xml',
			import_name: 'scan.xml',
			task_ids: ['K'],
			scope_object_ids: ['H1', 'H2'],
		}))
		expect(vi.mocked(saveImportedFile).mock.calls[0]?.[2].name).toBe('scan.xml')
		expect(createService).toHaveBeenCalledTimes(1)
		expect(createService).toHaveBeenCalledWith('T', 'H1', expect.objectContaining({ protocol: 'tcp', port: 22 }))
		expect(reportExcludedTargets).toHaveBeenCalledWith('E1', ['H2'])
		expect(wrapper.emitted('imported')).toEqual([['X-001', '']])
	})

	it('garde l’import acquis quand un service ou le signalement échoue', async () => {
		vi.mocked(createService).mockRejectedValueOnce(new Error('réseau'))
		vi.mocked(reportExcludedTargets).mockRejectedValueOnce(new Error('réseau'))
		const wrapper = await mountWithFile(SCAN)
		await wrapper.get('form').trigger('submit')
		await flushPromises()

		expect(createService).toHaveBeenCalledTimes(2)
		const [reference, warning] = wrapper.emitted('imported')?.[0] as [string, string]
		expect(reference).toBe('X-001')
		expect(warning).toContain('signalement')
		expect(warning).toContain('1 service')
	})

	it('refuse un fichier trop volumineux ou hostile, avant tout envoi', async () => {
		const large = await mountWithFile(SCAN, 10)
		expect(large.get('[role="alert"]').text()).toContain('trop volumineux')

		const hostile = await mountWithFile('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><nmaprun args="&e;"/>')
		expect(hostile.get('[role="alert"]').text()).toContain('entités')
		expect(fetchLinkCandidates).not.toHaveBeenCalled()
		expect(createExecution).not.toHaveBeenCalled()
	})
})
