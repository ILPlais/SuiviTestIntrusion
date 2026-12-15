/**
 * Rendu des diagrammes Mermaid (engagement-6, 13.04 « Rendu des contenus hostiles »).
 *
 * - Mermaid est chargé à la demande (morceau séparé du build) : seuls les
 *   écrans qui affichent un diagramme le téléchargent.
 * - `securityLevel: 'strict'` : pas de clic ni de script dans le diagramme,
 *   libellés encodés par Mermaid.
 * - Libellés en texte SVG (`htmlLabels: false`) : DOMPurify retire
 *   `foreignObject`, où Mermaid placerait sinon des libellés HTML.
 * - Le SVG produit est assaini par DOMPurify et typé par la politique Trusted
 *   Types `sti-render` avant insertion (trustedHtml) ; Mermaid, qui écrit du
 *   HTML brut pendant le calcul, passe par la politique `default`.
 * - Une source invalide ne laisse aucun diagramme d'erreur dans la page
 *   (`suppressErrorRendering`) : l'erreur est renvoyée à l'appelant, qui
 *   l'affiche comme du texte.
 */
import { trustedHtml } from '../security/trustedTypes'

/** API de Mermaid, telle que l'expose son module. */
type MermaidApi = typeof import('mermaid')['default']

/** Résultat d'un rendu : le SVG prêt à insérer, ou le message d'erreur de Mermaid. */
export type MermaidResult = { svg: unknown, error: null } | { svg: null, error: string }

/** Chargement de Mermaid, partagé par tous les rendus. */
let loading: Promise<MermaidApi> | null = null

/** Compteur des rendus : chaque SVG reçoit un identifiant unique dans la page. */
let renders = 0

/**
 * Charge Mermaid une fois, puis le configure pour le thème courant. Un
 * chargement échoué (réseau coupé, morceau disparu après un déploiement)
 * n'est pas gardé : le rendu suivant le retente.
 *
 * @param dark Vrai pour le thème sombre (Catppuccin Mocha).
 * @returns L'API de Mermaid, configurée.
 */
async function loadMermaid(dark: boolean): Promise<MermaidApi> {
	loading ??= import('mermaid').then((module) => module.default, (caught: unknown) => {
		loading = null
		throw caught
	})
	const mermaid = await loading
	mermaid.initialize({
		startOnLoad: false,
		securityLevel: 'strict',
		// Clés qu'une directive `%%{init}%%` de la source ne peut pas changer, à toute
		// profondeur : liste par défaut de Mermaid, plus les libellés en HTML, le CSS
		// libre et la configuration de son assainisseur (13.04).
		secure: ['secure', 'securityLevel', 'startOnLoad', 'maxTextSize', 'suppressErrorRendering', 'maxEdges', 'htmlLabels', 'themeCSS', 'dompurifyConfig'],
		suppressErrorRendering: true,
		theme: dark ? 'dark' : 'default',
		htmlLabels: false,
		flowchart: { htmlLabels: false },
		fontFamily: 'Cascadia Code, monospace',
		maxTextSize: 50_000,
	})

	return mermaid
}

/**
 * Vrai si la page affiche le thème sombre (attribut posé par theme.ts).
 *
 * @returns Vrai pour Catppuccin Mocha.
 */
export function prefersDarkDiagram(): boolean {
	return globalThis.document?.documentElement.getAttribute('data-webtui-theme') === 'catppuccin-mocha'
}

/**
 * Rend une source Mermaid en SVG assaini.
 *
 * @param source Source Mermaid, d'origine non fiable.
 * @param dark Vrai pour le thème sombre.
 * @returns Le SVG typé pour l'insertion, ou le message d'erreur (source
 *   invalide ou Mermaid impossible à charger) ; ne rejette jamais.
 */
export async function renderMermaid(source: string, dark = prefersDarkDiagram()): Promise<MermaidResult> {
	renders += 1
	const id = `sti-mermaid-${renders}`

	try {
		const mermaid = await loadMermaid(dark)
		const { svg } = await mermaid.render(id, source)

		return { svg: trustedHtml(svg), error: null }
	} catch (caught) {
		return { svg: null, error: caught instanceof Error ? caught.message : String(caught) }
	}
}
