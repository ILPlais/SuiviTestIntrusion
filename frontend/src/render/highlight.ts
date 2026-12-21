/**
 * Coloration syntaxique des commandes et sorties d'outils (deroulement-6,
 * 11.08 « Affichage ») par PrismJS.
 *
 * Le texte déchiffré est coloré par `Prism.highlight`, qui échappe le texte et
 * ne produit que des `<span class="token …">` ; le résultat passe quand même
 * par DOMPurify, limité aux `span` et à l'attribut `class`, puis est typé par
 * la politique Trusted Types `sti-render` (13.04). Prism ne touche jamais le
 * DOM : la coloration automatique au chargement est coupée (`manual`).
 *
 * Langages chargés : le minimum du CDC (bash, shell, powershell, python, php,
 * javascript, sql, json, xml, yaml, markup, http, diff, ini). Une autre
 * grammaire s'ajoute par une ligne d'import, sans changer le cœur.
 */
import DOMPurify, { type Config } from 'dompurify'
import Prism from 'prismjs'
import 'prismjs/components/prism-markup-templating'
import 'prismjs/components/prism-bash'
import 'prismjs/components/prism-powershell'
import 'prismjs/components/prism-python'
import 'prismjs/components/prism-php'
import 'prismjs/components/prism-sql'
import 'prismjs/components/prism-json'
import 'prismjs/components/prism-yaml'
import 'prismjs/components/prism-http'
import 'prismjs/components/prism-diff'
import 'prismjs/components/prism-ini'
import { trustedHtml } from '../security/trustedTypes'

// Aucune coloration automatique de la page : seul ce module appelle Prism.
Prism.manual = true

/** Langages proposés pour une commande ou une sortie (liste de l'API). */
export const LANGUAGES = ['bash', 'shell', 'powershell', 'python', 'php', 'javascript', 'sql', 'json', 'xml', 'yaml', 'markup', 'http', 'diff', 'ini'] as const

/** Seuls éléments et attributs produits par Prism. */
const HIGHLIGHT_PURIFY: Config = { ALLOWED_TAGS: ['span'], ALLOWED_ATTR: ['class'] }

/**
 * Échappe un texte pour l'insérer comme HTML.
 *
 * @param text Texte brut.
 * @returns Le texte échappé.
 */
function escapeHtml(text: string): string {
	return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

/**
 * HTML coloré d'un texte, sous forme de chaîne assainie.
 *
 * @param code Texte déchiffré.
 * @param language Langage PrismJS, ou null pour du texte brut.
 * @returns Le HTML coloré (texte échappé sans langage connu).
 */
export function highlightToHtml(code: string, language: string | null): string {
	const grammar = language === null ? undefined : Prism.languages[language]
	const html = grammar === undefined || language === null ? escapeHtml(code) : Prism.highlight(code, grammar, language)

	return DOMPurify.sanitize(html, HIGHLIGHT_PURIFY) as string
}

/**
 * HTML coloré prêt à insérer, typé par la politique `sti-render`.
 *
 * @param code Texte déchiffré.
 * @param language Langage PrismJS, ou null pour du texte brut.
 * @returns Le HTML assaini et typé.
 */
export function highlightToTrustedHtml(code: string, language: string | null): unknown {
	const html = highlightToHtml(code, language)

	return html === '' ? '' : trustedHtml(html)
}
