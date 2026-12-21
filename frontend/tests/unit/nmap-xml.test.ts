/**
 * Analyse et rapprochement d'un fichier Nmap XML (deroulement-7) : fichier
 * réel (métadonnées, hôtes actifs, ports ouverts), fichiers hostiles (entités,
 * XML tronqué ou mal formé, autre document, charges XSS gardées comme texte),
 * rapprochement par adresse IP exacte et services déjà déclarés écartés.
 */
import { describe, expect, it } from 'vitest'
import type { ScopeObject } from '../../src/api/scope'
import { matchScan, NmapImportError, normalizeAddress, parseNmapXml } from '../../src/utils/nmapXml'

/** Extrait d'un vrai `nmap -sV -oX` (7.95), deux hôtes actifs et un hôte éteint. */
const NMAP_SAMPLE = `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE nmaprun>
<?xml-stylesheet href="file:///usr/bin/../share/nmap/nmap.xsl" type="text/xsl"?>
<nmaprun scanner="nmap" args="nmap -sV -oX scan.xml 203.0.113.0/24" start="1766307600" startstr="Sun Dec 21 09:00:00 2025" version="7.95" xmloutputversion="1.05">
<scaninfo type="syn" protocol="tcp" numservices="1000" services="1-1000"/>
<host starttime="1766307601" endtime="1766307650"><status state="up" reason="echo-reply" reason_ttl="63"/>
<address addr="203.0.113.10" addrtype="ipv4"/>
<address addr="00:11:22:33:44:55" addrtype="mac"/>
<hostnames><hostname name="web.example.test" type="PTR"/></hostnames>
<ports><extraports state="closed" count="997"/>
<port protocol="tcp" portid="22"><state state="open" reason="syn-ack" reason_ttl="63"/><service name="ssh" product="OpenSSH" version="9.6p1" method="probed" conf="10"/></port>
<port protocol="tcp" portid="80"><state state="open" reason="syn-ack" reason_ttl="63"/><service name="http" product="nginx" version="1.26.0" method="probed" conf="10"/></port>
<port protocol="tcp" portid="443"><state state="filtered" reason="no-response" reason_ttl="0"/><service name="https" method="table" conf="3"/></port>
</ports></host>
<host><status state="up" reason="echo-reply"/><address addr="203.0.113.66" addrtype="ipv4"/>
<ports><port protocol="udp" portid="161"><state state="open"/><service name="snmp"/></port></ports></host>
<host><status state="up" reason="echo-reply"/><address addr="203.0.113.99" addrtype="ipv4"/></host>
<host><status state="down" reason="no-response"/><address addr="203.0.113.200" addrtype="ipv4"/></host>
<runstats><finished time="1766307660" timestr="Sun Dec 21 09:01:00 2025" elapsed="60.00" exit="success"/><hosts up="3" down="253" total="256"/></runstats>
</nmaprun>
`

/**
 * Objet du périmètre pour les tests.
 *
 * @param fields Champs à remplacer.
 * @returns Un objet complet.
 */
function scopeObject(fields: Partial<ScopeObject>): ScopeObject {
	return {
		id: 'S', test_id: 'T', type: 'host', parent_id: null, label: '', included: true, comment: null, constraints: null,
		created_at: '', updated_at: '', can_manage: true, ...fields,
	}
}

describe('parseNmapXml', () => {
	it('lit les métadonnées, les hôtes actifs et leurs ports ouverts', () => {
		const scan = parseNmapXml(NMAP_SAMPLE)

		expect(scan.version).toBe('7.95')
		expect(scan.command).toBe('nmap -sV -oX scan.xml 203.0.113.0/24')
		expect(scan.startedAt).toBe('2025-12-21T09:00:00.000Z')
		expect(scan.endedAt).toBe('2025-12-21T09:01:00.000Z')
		expect(scan.hosts.map((host) => host.addresses)).toEqual([['203.0.113.10'], ['203.0.113.66'], ['203.0.113.99']])
		expect(scan.hosts[0]?.hostname).toBe('web.example.test')
		expect(scan.hosts[0]?.ports).toEqual([
			{ protocol: 'tcp', port: 22, name: 'ssh', version: 'OpenSSH 9.6p1' },
			{ protocol: 'tcp', port: 80, name: 'http', version: 'nginx 1.26.0' },
		])
		expect(scan.hosts[1]?.ports).toEqual([{ protocol: 'udp', port: 161, name: 'snmp', version: null }])
	})

	it('refuse les entités, le XML tronqué ou mal formé et les autres documents', () => {
		const cases: [string, string][] = [
			['<?xml version="1.0"?><!DOCTYPE nmaprun [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><nmaprun args="&xxe;"/>', 'entities'],
			['<!DOCTYPE x [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;">]><nmaprun/>', 'entities'],
			[NMAP_SAMPLE.slice(0, NMAP_SAMPLE.length / 2), 'malformed'],
			['pas du XML', 'malformed'],
			['<?xml version="1.0"?><html><body/></html>', 'not_nmap'],
		]
		for (const [text, reason] of cases) {
			expect(() => parseNmapXml(text)).toThrowError(NmapImportError)
			try {
				parseNmapXml(text)
			} catch (caught) {
				expect((caught as NmapImportError).reason).toBe(reason)
			}
		}
	})

	it('garde comme texte les charges hostiles et écarte les ports invalides', () => {
		const scan = parseNmapXml(`<nmaprun version="&lt;script&gt;alert(1)&lt;/script&gt;" args="nmap &quot;&gt;&lt;img src=x onerror=alert(2)&gt;" start="x">
<host><status state="up"/><address addr="203.0.113.10" addrtype="ipv4"/><hostnames><hostname name="&lt;b&gt;gras&lt;/b&gt;"/></hostnames>
<ports><port protocol="tcp" portid="99999"><state state="open"/></port><port protocol="sctp" portid="80"><state state="open"/></port>
<port protocol="tcp" portid="8080"><state state="open"/><service name="&lt;svg onload=alert(3)&gt;"/></port></ports></host></nmaprun>`)

		expect(scan.version).toBe('<script>alert(1)</script>')
		expect(scan.command).toBe('nmap "><img src=x onerror=alert(2)>')
		expect(scan.startedAt).toBeNull()
		expect(scan.hosts[0]?.hostname).toBe('<b>gras</b>')
		expect(scan.hosts[0]?.ports).toEqual([{ protocol: 'tcp', port: 8080, name: '<svg onload=alert(3)>', version: null }])
	})
})

describe('matchScan', () => {
	it('rapproche par adresse exacte et ne repropose pas les services déclarés', () => {
		const web = scopeObject({ id: 'H1', label: '203.0.113.10', host: { address: '203.0.113.10', hostname: null, operating_system: null } })
		const excluded = scopeObject({ id: 'H2', label: '203.0.113.66', included: false, host: { address: '203.0.113.66', hostname: null, operating_system: null } })
		const range = scopeObject({ id: 'H3', label: '203.0.113.0/24', host: { address: '203.0.113.0/24', hostname: null, operating_system: null } })
		const ssh = scopeObject({ id: 'V1', type: 'service', parent_id: 'H1', label: '22/tcp', service: { protocol: 'tcp', port: 22, name: 'ssh', version: null } })
		const matching = matchScan(parseNmapXml(NMAP_SAMPLE), [web, excluded, range, ssh])

		expect(matching.matched.map((match) => match.host.id)).toEqual(['H1', 'H2'])
		expect(matching.matched[0]?.newPorts.map((port) => port.port)).toEqual([80])
		expect(matching.matched[1]?.newPorts.map((port) => port.port)).toEqual([161])
		expect(matching.unknown.map((host) => host.addresses[0])).toEqual(['203.0.113.99'])
	})

	it('rapproche une IPv6 saisie sous forme développée', () => {
		expect(normalizeAddress('2001:0DB8:0:0:0:0:0:1')).toBe('2001:db8::1')
		expect(normalizeAddress('2001:db8::/64')).toBe('2001:db8::/64')
		expect(normalizeAddress('203.0.113.10')).toBe('203.0.113.10')
	})
})
