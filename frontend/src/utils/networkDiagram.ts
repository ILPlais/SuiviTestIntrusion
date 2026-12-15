/**
 * Génération initiale du diagramme du réseau (engagement-6, 11.07) : une source
 * Mermaid tirée des machines déclarées dans le périmètre, que l'équipe complète
 * ensuite (liaisons, zones, équipements). Le périmètre ne dit rien de la
 * topologie : chaque machine est reliée au nœud « Internet », en pointillé si
 * elle est exclue.
 *
 * Les libellés viennent de saisies : ils sont échappés avec les codes d'entité
 * de Mermaid, pour qu'aucun caractère ne sorte de son nœud, ne forme du HTML ni
 * une directive `%%{…}%%` (Mermaid les cherche dans toute la source, libellés compris).
 * Le rendu reste de toute façon strict et assaini (render/mermaid.ts, 13.04).
 */
import { groupScope, type ScopeObject } from '../api/scope'

/** Textes du diagramme, fournis par l'appelant dans la langue de l'interface. */
export interface DiagramLabels {
	/** Commentaire placé en tête de la source. */
	comment: string
	/** Libellé du nœud Internet. */
	internet: string
	/** Mention d'une machine exclue du périmètre. */
	excluded: string
}

/**
 * Échappe un texte pour un libellé Mermaid entre guillemets : `#` d'abord (il
 * introduit les codes d'entité), puis `%`, accolades (directives `%%{…}%%`),
 * guillemets, chevrons, accent grave et fins de ligne.
 *
 * @param text Texte saisi par un utilisateur.
 * @returns Le texte, sûr dans `["…"]`.
 */
export function escapeMermaidLabel(text: string): string {
	return text
		.replace(/#/g, '#35;')
		.replace(/%/g, '#37;')
		.replace(/\{/g, '#123;')
		.replace(/\}/g, '#125;')
		.replace(/"/g, '#quot;')
		.replace(/</g, '#lt;')
		.replace(/>/g, '#gt;')
		.replace(/`/g, '#96;')
		.replace(/[\r\n]+/g, ' ')
}

/**
 * Libellé court d'un service : « 443/tcp https », suivi de la mention
 * d'exclusion pour un service exclu du périmètre.
 *
 * @param service Objet du périmètre de type service.
 * @param excluded Mention d'un objet exclu (« exclu »).
 * @returns Le libellé.
 */
function serviceLabel(service: ScopeObject, excluded: string): string {
	const detail = service.service
	const label = detail ? `${detail.port}/${detail.protocol}${detail.name ? ` ${detail.name}` : ''}` : service.label

	return service.included ? label : `${label} (${excluded})`
}

/**
 * Produit la source Mermaid initiale à partir du périmètre réseau.
 *
 * @param objects Objets du périmètre du test (machines, services, comptes).
 * @param labels Textes du diagramme.
 * @returns La source Mermaid (flowchart), terminée par une fin de ligne.
 */
export function generateNetworkDiagram(objects: readonly ScopeObject[], labels: DiagramLabels): string {
	const lines = [
		`%% ${labels.comment.replace(/[\r\n]+/g, ' ')}`,
		'flowchart TB',
		`\tinternet(("${escapeMermaidLabel(labels.internet)}"))`,
	]

	groupScope(objects).hosts.forEach((entry, index) => {
		const node = `h${index + 1}`
		const host = entry.host
		const title = host.included ? host.label : `${host.label} (${labels.excluded})`
		const parts = [title]
		if (host.host && host.host.address !== host.label) {
			parts.push(host.host.address)
		}
		if (entry.services.length > 0) {
			parts.push(entry.services.map((service) => serviceLabel(service, labels.excluded)).join(' · '))
		}

		const text = parts.map(escapeMermaidLabel).join('<br/>')
		lines.push(`\t${node}["${text}"]${host.included ? '' : ':::excluded'}`)
		lines.push(`\tinternet ${host.included ? '---' : '-.-'} ${node}`)
	})

	lines.push('\tclassDef excluded stroke-dasharray: 5 5')

	return `${lines.join('\n')}\n`
}
