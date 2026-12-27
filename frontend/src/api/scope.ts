/**
 * Périmètre d'un test (engagement-4 et engagement-7, 11.07) : types renvoyés par
 * l'API et regroupement pour l'affichage (machines et leurs services, comptes de
 * test, applications avec leur hébergement et leurs comptes, ressources cloud).
 */

import type { CheckOption } from '../utils/checkMenu'

/** Type d'un objet du périmètre en V1. */
export type ScopeObjectType = 'host' | 'service' | 'account' | 'application' | 'cloud_resource'

/** Sous-modules activables en plus du réseau, toujours actif (engagement-7). */
export type ActivableScopeModule = 'applications' | 'cloud'

/** Sous-modules activables, dans l'ordre d'affichage. */
export const ACTIVABLE_SCOPE_MODULES: readonly ActivableScopeModule[] = ['applications', 'cloud']

/** Type d'une application. */
export type ApplicationKind = 'web' | 'api' | 'mobile'

/** Types d'application proposés. */
export const APPLICATION_KINDS: readonly ApplicationKind[] = ['web', 'api', 'mobile']

/** Environnement d'une application : production, préproduction, recette. */
export type ApplicationEnvironment = 'production' | 'staging' | 'testing'

/** Environnements proposés. */
export const APPLICATION_ENVIRONMENTS: readonly ApplicationEnvironment[] = ['production', 'staging', 'testing']

/** Documentation fournie avec une application. */
export type ApplicationDocumentation = 'openapi' | 'graphql' | 'postman' | 'source_code'

/** Documentations proposées. */
export const APPLICATION_DOCUMENTATION: readonly ApplicationDocumentation[] = ['openapi', 'graphql', 'postman', 'source_code']

/** Fournisseur d'une ressource cloud ou SaaS. */
export type CloudProvider = 'aws' | 'azure' | 'gcp' | 'saas' | 'other'

/** Fournisseurs proposés. */
export const CLOUD_PROVIDERS: readonly CloudProvider[] = ['aws', 'azure', 'gcp', 'saas', 'other']

/** Type d'une ressource cloud ou SaaS. */
export type CloudResourceKind = 'account' | 'identity_tenant' | 'kubernetes_cluster' | 'container_registry' | 'ci_cd' | 'saas_service'

/** Types de ressource proposés. */
export const CLOUD_RESOURCE_KINDS: readonly CloudResourceKind[] = ['account', 'identity_tenant', 'kubernetes_cluster', 'container_registry', 'ci_cd', 'saas_service']

/** Protocole d'un service. */
export type ServiceProtocol = 'tcp' | 'udp'

/** Protocoles proposés dans les formulaires. */
export const SERVICE_PROTOCOLS: readonly ServiceProtocol[] = ['tcp', 'udp']

/** Détail d'une machine. */
export interface ScopeHostDetail {
	/** Adresse IPv4, IPv6 ou plage CIDR. */
	address: string
	hostname: string | null
	operating_system: string | null
}

/** Détail d'un service ; son parent est une machine. */
export interface ScopeServiceDetail {
	protocol: ServiceProtocol
	port: number
	name: string | null
	version: string | null
}

/** Détail d'un compte de test : jamais de secret (chiffré dans la GED, engagement-7). */
export interface ScopeAccountDetail {
	username: string
	role_description: string | null
}

/** Détail d'une application ; son parent est son hébergement (machine ou ressource cloud). */
export interface ScopeApplicationDetail {
	kind: ApplicationKind
	/** URL d'une application web ou d'une API, identifiant de paquet d'une application mobile. */
	locator: string
	version: string | null
	environment: ApplicationEnvironment | null
	/** Plateformes et versions minimales (mobile). */
	platforms: string | null
	documentation: ApplicationDocumentation[] | null
	excluded_functions: string | null
}

/** Détail d'une ressource cloud ou SaaS. */
export interface ScopeCloudResourceDetail {
	provider: CloudProvider
	kind: CloudResourceKind
	/** Identifiant chez le fournisseur : compte, abonnement, projet, tenant… */
	identifier: string
	regions: string | null
	services_included: string | null
	services_excluded: string | null
	/** Accès fourni à l'équipe (rôle, compte d'audit), sans secret. */
	access: string | null
	authorization_reference: string | null
	/** Date de l'autorisation, AAAA-MM-JJ. */
	authorization_date: string | null
	cost_constraints: string | null
}

/** Objet du périmètre (GET /api/v1/tests/{id}/scope-objects). */
export interface ScopeObject {
	id: string
	test_id: string
	type: ScopeObjectType
	/** Machine d'un service, machine ou application d'un compte, hébergement d'une application, sinon null. */
	parent_id: string | null
	label: string
	included: boolean
	comment: string | null
	/** Plages horaires interdites et contraintes de disponibilité. */
	constraints: string | null
	/** Présent pour une machine. */
	host?: ScopeHostDetail
	/** Présent pour un service. */
	service?: ScopeServiceDetail
	/** Présent pour un compte. */
	account?: ScopeAccountDetail
	/** Présent pour une application. */
	application?: ScopeApplicationDetail
	/** Présent pour une ressource cloud ou SaaS. */
	cloud_resource?: ScopeCloudResourceDetail
	created_at: string
	updated_at: string
	/** Vrai si l'utilisateur peut modifier le périmètre. */
	can_manage: boolean
}

/** Une machine et ses services. */
export interface HostEntry {
	host: ScopeObject
	services: ScopeObject[]
}

/** Un compte et le libellé de sa machine ou de son application (null s'il n'est rattaché à aucune). */
export interface AccountEntry {
	account: ScopeObject
	parentLabel: string | null
}

/** Une application, le libellé de son hébergement et ses comptes de test. */
export interface ApplicationEntry {
	application: ScopeObject
	/** Machine ou ressource cloud qui l'héberge, ou null. */
	hostingLabel: string | null
	/** Comptes de test de l'application, triés par libellé. */
	accounts: ScopeObject[]
}

/** Périmètre regroupé pour l'affichage. */
export interface GroupedScope {
	/** Machines triées par libellé, chacune avec ses services triés par port. */
	hosts: HostEntry[]
	/** Comptes triés par libellé, ceux des applications compris. */
	accounts: AccountEntry[]
	/** Applications triées par libellé. */
	applications: ApplicationEntry[]
	/** Ressources cloud et SaaS triées par libellé. */
	cloudResources: ScopeObject[]
	/** Services dont la machine manque à la liste (ne devrait pas arriver). */
	orphans: ScopeObject[]
}

/**
 * Compare deux libellés dans l'ordre alphabétique français, chiffres compris.
 *
 * @param a Premier objet.
 * @param b Second objet.
 * @returns Négatif, nul ou positif.
 */
function byLabel(a: ScopeObject, b: ScopeObject): number {
	return a.label.localeCompare(b.label, 'fr', { numeric: true })
}

/**
 * Range les objets du périmètre : machines et leurs services, comptes,
 * applications avec leur hébergement et leurs comptes, ressources cloud.
 *
 * @param objects Objets du périmètre d'un test, dans un ordre quelconque.
 * @returns Le périmètre regroupé et trié.
 */
export function groupScope(objects: readonly ScopeObject[]): GroupedScope {
	const hosts = new Map<string, HostEntry>()
	for (const object of objects) {
		if (object.type === 'host') {
			hosts.set(object.id, { host: object, services: [] })
		}
	}

	const byId = new Map(objects.map((object) => [object.id, object]))
	const applications = new Map<string, ApplicationEntry>()
	const cloudResources: ScopeObject[] = []
	for (const object of objects) {
		if (object.type === 'application') {
			const hosting = object.parent_id === null ? undefined : byId.get(object.parent_id)
			applications.set(object.id, { application: object, hostingLabel: hosting?.label ?? null, accounts: [] })
		} else if (object.type === 'cloud_resource') {
			cloudResources.push(object)
		}
	}

	const orphans: ScopeObject[] = []
	const accounts: AccountEntry[] = []
	for (const object of objects) {
		if (object.type === 'service') {
			const entry = object.parent_id === null ? undefined : hosts.get(object.parent_id)
			if (entry) {
				entry.services.push(object)
			} else {
				orphans.push(object)
			}
		} else if (object.type === 'account') {
			const parent = object.parent_id === null ? undefined : byId.get(object.parent_id)
			accounts.push({ account: object, parentLabel: parent?.label ?? null })
			if (object.parent_id !== null) {
				applications.get(object.parent_id)?.accounts.push(object)
			}
		}
	}

	for (const entry of hosts.values()) {
		entry.services.sort((a, b) => (a.service?.port ?? 0) - (b.service?.port ?? 0)
			|| (a.service?.protocol ?? '').localeCompare(b.service?.protocol ?? ''))
	}

	return {
		hosts: [...hosts.values()].sort((a, b) => byLabel(a.host, b.host)),
		accounts: accounts.sort((a, b) => byLabel(a.account, b.account)),
		applications: [...applications.values()]
			.map((entry) => ({ ...entry, accounts: entry.accounts.sort(byLabel) }))
			.sort((a, b) => byLabel(a.application, b.application)),
		cloudResources: cloudResources.sort(byLabel),
		orphans,
	}
}

/** Ordre des types dans les menus de choix des cibles. */
const OPTION_ORDER: readonly ScopeObjectType[] = ['host', 'service', 'account', 'application', 'cloud_resource']

/**
 * Objets du périmètre proposés par un menu de choix (cibles d'une tâche ou
 * d'une exécution, composants d'une vulnérabilité) : groupés par type, un
 * service ou un compte avec la machine qui le porte, sans quoi deux
 * « 443/tcp https » ne se distinguent pas, et les exclus signalés.
 *
 * @param objects Objets du périmètre.
 * @param t Fonction de traduction.
 * @returns Les choix du menu.
 */
export function scopeOptions(objects: readonly ScopeObject[], t: (key: string, values?: Record<string, unknown>) => string): CheckOption[] {
	const labels = new Map(objects.map((object) => [object.id, object.label]))

	return OPTION_ORDER.flatMap((type) => objects.filter((object) => object.type === type).map((object) => {
		const parent = object.parent_id === null ? undefined : labels.get(object.parent_id)
		const short = parent === undefined ? object.label : t('scope.optionOn', { label: object.label, parent })

		return {
			value: object.id,
			label: object.included ? short : t('scope.optionExcluded', { label: short }),
			short,
			group: t(`scope.optionGroups.${type}`),
		}
	}))
}
