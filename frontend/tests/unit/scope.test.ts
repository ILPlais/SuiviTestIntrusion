/**
 * Regroupement du périmètre pour l'affichage (engagement-4 et engagement-7) :
 * chaque machine avec ses services triés par port, les comptes avec le libellé
 * de leur machine ou de leur application, les applications avec leur
 * hébergement et leurs comptes, les ressources cloud.
 */
import { describe, expect, it } from 'vitest'
import { groupScope, type ScopeObject } from '../../src/api/scope'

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

describe('groupScope', () => {
	it('range les services sous leur machine, triés par port puis protocole', () => {
		const web = object({ id: 'H1', type: 'host', label: 'srv-web01', host: { address: '203.0.113.10', hostname: 'srv-web01', operating_system: null } })
		const objects = [
			object({ id: 'S2', type: 'service', label: '443/tcp https', parent_id: 'H1', service: { protocol: 'tcp', port: 443, name: 'https', version: null } }),
			web,
			object({ id: 'S3', type: 'service', label: '22/udp', parent_id: 'H1', service: { protocol: 'udp', port: 22, name: null, version: null } }),
			object({ id: 'S1', type: 'service', label: '22/tcp ssh', parent_id: 'H1', service: { protocol: 'tcp', port: 22, name: 'ssh', version: null } }),
		]

		const grouped = groupScope(objects)

		expect(grouped.hosts).toHaveLength(1)
		expect(grouped.hosts[0]?.host).toBe(web)
		expect(grouped.hosts[0]?.services.map((service) => service.id)).toEqual(['S1', 'S3', 'S2'])
	})

	it('trie les machines par libellé et donne aux comptes le libellé de leur machine', () => {
		const objects = [
			object({ id: 'H2', type: 'host', label: 'srv-mail01', host: { address: '203.0.113.20', hostname: 'srv-mail01', operating_system: null } }),
			object({ id: 'H1', type: 'host', label: 'srv-api01', host: { address: '203.0.113.11', hostname: 'srv-api01', operating_system: null } }),
			object({ id: 'A1', type: 'account', label: 'admin', parent_id: 'H2', account: { username: 'admin', role_description: null } }),
			object({ id: 'A2', type: 'account', label: 'client.test1', account: { username: 'client.test1', role_description: 'Client' } }),
		]

		const grouped = groupScope(objects)

		expect(grouped.hosts.map((entry) => entry.host.label)).toEqual(['srv-api01', 'srv-mail01'])
		expect(grouped.accounts.map((entry) => [entry.account.id, entry.parentLabel])).toEqual([['A1', 'srv-mail01'], ['A2', null]])
	})

	it('écarte un service dont la machine n\'est pas dans la liste', () => {
		const grouped = groupScope([
			object({ id: 'S1', type: 'service', label: '22/tcp', parent_id: 'H9', service: { protocol: 'tcp', port: 22, name: null, version: null } }),
		])

		expect(grouped.hosts).toEqual([])
		expect(grouped.orphans.map((orphan) => orphan.id)).toEqual(['S1'])
	})
})

describe('groupScope : applications et ressources cloud (engagement-7)', () => {
	it('donne à chaque application son hébergement et ses comptes, triés par libellé', () => {
		const objects = [
			object({ id: 'H1', type: 'host', label: 'srv-web01', host: { address: '203.0.113.10', hostname: 'srv-web01', operating_system: null } }),
			object({ id: 'C1', type: 'cloud_resource', label: 'eks-prod', cloud_resource: { provider: 'aws', kind: 'kubernetes_cluster', identifier: 'eks-prod', regions: null, services_included: null, services_excluded: null, access: null, authorization_reference: null, authorization_date: null, cost_constraints: null } }),
			object({ id: 'P2', type: 'application', label: 'https://intranet.example.org', parent_id: 'H1', application: { kind: 'web', locator: 'https://intranet.example.org', version: null, environment: null, platforms: null, documentation: null, excluded_functions: null } }),
			object({ id: 'P1', type: 'application', label: 'https://api.example.org', parent_id: 'C1', application: { kind: 'api', locator: 'https://api.example.org', version: '2', environment: 'staging', platforms: null, documentation: ['openapi'], excluded_functions: null } }),
			object({ id: 'P3', type: 'application', label: 'org.example.app', application: { kind: 'mobile', locator: 'org.example.app', version: null, environment: null, platforms: 'Android 10+', documentation: null, excluded_functions: null } }),
			object({ id: 'A2', type: 'account', label: 'lecteur', parent_id: 'P1', account: { username: 'lecteur', role_description: 'Lecture seule' } }),
			object({ id: 'A1', type: 'account', label: 'admin', parent_id: 'P1', account: { username: 'admin', role_description: 'Administrateur' } }),
		]

		const grouped = groupScope(objects)

		expect(grouped.applications.map((entry) => [entry.application.id, entry.hostingLabel, entry.accounts.map((account) => account.id)])).toEqual([
			['P1', 'eks-prod', ['A1', 'A2']],
			['P2', 'srv-web01', []],
			['P3', null, []],
		])
		expect(grouped.accounts.map((entry) => [entry.account.id, entry.parentLabel])).toEqual([['A1', 'https://api.example.org'], ['A2', 'https://api.example.org']])
		expect(grouped.cloudResources.map((resource) => resource.id)).toEqual(['C1'])
		expect(grouped.orphans).toEqual([])
	})

	it('trie les ressources cloud par libellé', () => {
		/**
		 * Service SaaS minimal.
		 *
		 * @param id Identifiant de l'objet.
		 * @param label Libellé et identifiant chez l'éditeur.
		 * @returns La ressource cloud.
		 */
		function resource(id: string, label: string): ScopeObject {
			return object({ id, type: 'cloud_resource', label, cloud_resource: { provider: 'saas', kind: 'saas_service', identifier: label, regions: null, services_included: null, services_excluded: null, access: null, authorization_reference: null, authorization_date: null, cost_constraints: null } })
		}

		expect(groupScope([resource('C2', 'crm.example.com'), resource('C1', 'abonnement-prod')]).cloudResources.map((entry) => entry.id)).toEqual(['C1', 'C2'])
	})
})
