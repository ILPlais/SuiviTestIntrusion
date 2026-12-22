/**
 * Analyse d'un fichier Nmap XML (`nmap -oX`) dans le navigateur
 * (deroulement-7, 11.08 « Import de sorties natives »).
 *
 * Le fichier est hostile par nature :
 * - il est refusé s'il déclare une entité (`<!ENTITY`) : ni entité externe, ni
 *   expansion en cascade ; DOMParser ne charge de toute façon aucune ressource ;
 * - sa taille est bornée par l'appelant (paramètre de l'API) ;
 * - un fichier mal formé ou tronqué est refusé (élément `parsererror`) ;
 * - les valeurs extraites restent des chaînes, affichées comme du texte, et
 *   sont tronquées à une longueur raisonnable.
 */
import type { ScopeObject } from '../api/scope'
import { trustedXml } from '../security/trustedTypes'

/** Longueur maximale d'une valeur extraite (nom, version, commande). */
const MAX_VALUE = 2000

/** Raison d'un refus d'analyse. */
export type NmapParseError = 'entities' | 'malformed' | 'not_nmap'

/** Erreur d'analyse, portant sa raison. */
export class NmapImportError extends Error {
	/** Raison du refus. */
	readonly reason: NmapParseError

	/**
	 * Crée l'erreur.
	 *
	 * @param reason Raison du refus.
	 */
	constructor(reason: NmapParseError) {
		super(reason)
		this.reason = reason
	}
}

/** Port ouvert d'un hôte. */
export interface NmapPort {
	protocol: 'tcp' | 'udp'
	port: number
	/** Nom du service reconnu (`service@name`), ou null. */
	name: string | null
	/** Produit et version reconnus (`service@product`, `service@version`), ou null. */
	version: string | null
}

/** Hôte actif du balayage. */
export interface NmapHost {
	/** Adresses IPv4 et IPv6 de l'hôte. */
	addresses: string[]
	/** Premier nom d'hôte, ou null. */
	hostname: string | null
	ports: NmapPort[]
}

/** Contenu utile d'un balayage. */
export interface NmapScan {
	/** Version de Nmap (`nmaprun@version`), ou null. */
	version: string | null
	/** Commande (`nmaprun@args`), ou null. */
	command: string | null
	/** Début, ISO 8601 (`nmaprun@start`), ou null. */
	startedAt: string | null
	/** Fin, ISO 8601 (`runstats/finished@time`), ou null. */
	endedAt: string | null
	/** Hôtes dont l'état est `up`. */
	hosts: NmapHost[]
}

/**
 * Valeur d'un attribut, tronquée, ou null si elle est absente ou vide.
 *
 * @param element Élément lu.
 * @param name Nom de l'attribut.
 * @returns La valeur.
 */
function attribute(element: Element | null | undefined, name: string): string | null {
	const value = element?.getAttribute(name)?.trim() ?? ''

	return value === '' ? null : value.slice(0, MAX_VALUE)
}

/**
 * Date ISO 8601 d'un horodatage Unix en secondes.
 *
 * @param seconds Horodatage lu dans le fichier.
 * @returns La date, ou null si l'horodatage est absent ou invalide.
 */
function unixDate(seconds: string | null): string | null {
	if (seconds === null || !/^\d{1,12}$/.test(seconds)) {
		return null
	}
	const date = new Date(Number(seconds) * 1000)

	return Number.isNaN(date.getTime()) ? null : date.toISOString()
}

/**
 * Enfants directs d'un élément portant un nom.
 *
 * @param element Élément parent.
 * @param name Nom des enfants.
 * @returns Les enfants trouvés.
 */
function children(element: Element | null | undefined, name: string): Element[] {
	return element === null || element === undefined ? [] : [...element.children].filter((child) => child.tagName === name)
}

/**
 * Analyse le texte d'un fichier Nmap XML.
 *
 * @param text Contenu du fichier.
 * @returns Les métadonnées et les hôtes actifs.
 * @throws {NmapImportError} Entité déclarée, fichier mal formé ou qui n'est pas un balayage Nmap.
 */
export function parseNmapXml(text: string): NmapScan {
	if (/<!ENTITY/i.test(text)) {
		throw new NmapImportError('entities')
	}
	// Sous Trusted Types, une chaîne brute serait assainie comme du HTML par la
	// politique `default` et l'élément racine perdu : voir trustedXml.
	const document = new DOMParser().parseFromString(trustedXml(text), 'application/xml')
	if (document.getElementsByTagName('parsererror').length > 0) {
		throw new NmapImportError('malformed')
	}
	const root = document.documentElement
	if (root.tagName !== 'nmaprun') {
		throw new NmapImportError('not_nmap')
	}

	const hosts: NmapHost[] = []
	for (const host of children(root, 'host')) {
		if (attribute(children(host, 'status')[0], 'state') !== 'up') {
			continue
		}
		const addresses = children(host, 'address')
			.filter((address) => ['ipv4', 'ipv6'].includes(address.getAttribute('addrtype') ?? ''))
			.map((address) => attribute(address, 'addr'))
			.filter((address): address is string => address !== null)
		if (addresses.length === 0) {
			continue
		}
		const ports: NmapPort[] = []
		for (const port of children(children(host, 'ports')[0], 'port')) {
			const protocol = attribute(port, 'protocol')
			const number = Number(attribute(port, 'portid'))
			if (attribute(children(port, 'state')[0], 'state') !== 'open' || (protocol !== 'tcp' && protocol !== 'udp') || !Number.isInteger(number) || number < 1 || number > 65535) {
				continue
			}
			const service = children(port, 'service')[0]
			const version = [attribute(service, 'product'), attribute(service, 'version')].filter((part) => part !== null).join(' ')
			ports.push({ protocol, port: number, name: attribute(service, 'name'), version: version === '' ? null : version.slice(0, MAX_VALUE) })
		}
		hosts.push({
			addresses,
			hostname: attribute(children(children(host, 'hostnames')[0], 'hostname')[0], 'name'),
			ports,
		})
	}

	return {
		version: attribute(root, 'version'),
		command: attribute(root, 'args'),
		startedAt: unixDate(attribute(root, 'start')),
		endedAt: unixDate(attribute(children(children(root, 'runstats')[0], 'finished')[0], 'time')),
		hosts,
	}
}

/**
 * Adresse normalisée pour le rapprochement : une IPv6 est ramenée à sa forme
 * compressée en minuscules (celle que Nmap écrit), même saisie développée au
 * périmètre ; toute autre valeur est seulement mise en minuscules.
 *
 * @param address Adresse lue.
 * @returns L'adresse normalisée.
 */
export function normalizeAddress(address: string): string {
	const value = address.trim().toLowerCase()
	if (value.includes(':') && !value.includes('/')) {
		try {
			// L'analyseur d'URL du navigateur compresse l'IPv6 selon la RFC 5952.
			return new URL(`http://[${value}]/`).hostname.slice(1, -1)
		} catch {
			return value
		}
	}

	return value
}

/** Hôte du balayage rapproché d'une machine du périmètre. */
export interface NmapMatch {
	/** Machine du périmètre. */
	host: ScopeObject
	/** Hôte lu dans le fichier. */
	scanned: NmapHost
	/** Ports ouverts qui ne sont pas encore des services de la machine. */
	newPorts: NmapPort[]
}

/** Rapprochement d'un balayage avec le périmètre du test. */
export interface NmapMatching {
	/** Hôtes rapprochés d'une machine, incluse ou exclue. */
	matched: NmapMatch[]
	/** Hôtes inconnus du périmètre. */
	unknown: NmapHost[]
}

/**
 * Rapproche les hôtes actifs des machines du périmètre par adresse IP exacte
 * (11.08) ; une plage CIDR du périmètre n'est pas dépliée. Les ports ouverts
 * déjà déclarés comme services de la machine ne sont pas reproposés.
 *
 * @param scan Balayage analysé.
 * @param objects Objets du périmètre du test.
 * @returns Les hôtes rapprochés et les hôtes inconnus.
 */
export function matchScan(scan: NmapScan, objects: readonly ScopeObject[]): NmapMatching {
	const hosts = new Map<string, ScopeObject>()
	for (const object of objects) {
		if (object.type === 'host' && object.host !== undefined) {
			hosts.set(normalizeAddress(object.host.address), object)
		}
	}
	const matched: NmapMatch[] = []
	const unknown: NmapHost[] = []
	for (const scanned of scan.hosts) {
		const host = scanned.addresses.map((address) => hosts.get(normalizeAddress(address))).find((candidate) => candidate !== undefined)
		if (host === undefined) {
			unknown.push(scanned)
			continue
		}
		const declared = new Set(objects
			.filter((object) => object.type === 'service' && object.parent_id === host.id && object.service !== undefined)
			.map((object) => `${object.service?.protocol}/${object.service?.port}`))
		matched.push({ host, scanned, newPorts: scanned.ports.filter((port) => !declared.has(`${port.protocol}/${port.port}`)) })
	}

	return { matched, unknown }
}
