/**
 * Directive `v-focus-first` : un formulaire ouvert à la demande reçoit le focus
 * dans son premier champ et vient à l'écran, puis le rend au bouton qui l'a
 * ouvert quand il se referme.
 *
 * Sans elle, le clic sur « Ajouter… » semblerait sans effet quand le formulaire
 * s'ouvre hors de la vue ; à la fermeture, le focus retomberait en haut de la
 * page, et un utilisateur au clavier ou au lecteur d'écran perdrait sa place.
 */
import { nextTick, type Directive } from 'vue'

/** Champs de saisie, préférés à un bouton placé avant eux (« Aperçu »). */
const FIELDS = 'input:not([type="hidden"], :disabled), select:not(:disabled), textarea:not(:disabled)'

/** Dernier bouton activé : à l'ouverture d'un formulaire, celui qui l'ouvre. */
let lastButton: HTMLButtonElement | null = null
document.addEventListener('click', (event) => {
	lastButton = event.target instanceof Element ? event.target.closest('button') : null
}, true)

/** Bouton d'ouverture de chaque formulaire, avec son texte : `v-if` le recrée souvent. */
const openers = new WeakMap<HTMLElement, { button: HTMLButtonElement, name: string }>()

/**
 * Nom d'un bouton, pour le retrouver quand il a été recréé.
 *
 * @param button Bouton de la page.
 * @returns Son nom accessible explicite, sinon son texte.
 */
function nameOf(button: HTMLButtonElement): string {
	return button.getAttribute('aria-label') ?? button.textContent?.trim() ?? ''
}

/** À poser sur l'élément rendu par `v-if` à l'ouverture. */
export const vFocusFirst: Directive<HTMLElement> = {
	/**
	 * Retient le bouton d'ouverture, tant qu'il porte encore son texte.
	 *
	 * @param element Formulaire ou cadre ouvert.
	 */
	created(element: HTMLElement): void {
		if (lastButton !== null) {
			openers.set(element, { button: lastButton, name: nameOf(lastButton) })
		}
	},

	/**
	 * Donne le focus au premier champ de l'élément qui vient d'apparaître.
	 *
	 * @param element Formulaire ou cadre ouvert.
	 */
	mounted(element: HTMLElement): void {
		const target = element.querySelector<HTMLElement>(FIELDS) ?? element.querySelector<HTMLElement>('button:not(:disabled)')
		target?.focus({ preventScroll: true })
		// Absent de jsdom (tests unitaires).
		element.scrollIntoView?.({ block: 'nearest' })
	},

	/**
	 * Rend le focus au bouton d'ouverture, sauf s'il a déjà été placé ailleurs
	 * (avertissement, autre formulaire, autre écran).
	 *
	 * @param element Formulaire ou cadre refermé.
	 */
	unmounted(element: HTMLElement): void {
		const opener = openers.get(element)
		if (opener === undefined) {
			return
		}
		void nextTick(() => {
			if (document.activeElement !== null && document.activeElement !== document.body) {
				return
			}
			const button = opener.button.isConnected
				? opener.button
				: [...document.querySelectorAll('button')].find((candidate) => nameOf(candidate) === opener.name)
			button?.focus({ preventScroll: true })
		})
	},
}
