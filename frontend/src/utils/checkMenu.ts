/**
 * Règles du menu déroulant à choix multiple (components/CheckMenu.vue) : résumé
 * de ce qui est choisi, regroupement et filtre des choix, valeur exclusive.
 */

/** Choix d'un menu. */
export interface CheckOption {
	/** Valeur enregistrée. */
	value: string
	/** Texte du choix dans la liste. */
	label: string
	/** Texte court pour le résumé du menu fermé ; `label` par défaut. */
	short?: string
	/** Titre du groupe ; aucun par défaut. */
	group?: string
}

/** Groupe de choix affiché sous un même titre. */
export interface CheckGroup {
	/** Titre du groupe, vide pour les choix sans groupe. */
	name: string
	/** Choix du groupe. */
	options: CheckOption[]
}

/** Nombre de choix cités en entier dans le résumé ; les suivants sont comptés. */
const SHOWN = 3

/**
 * Texte sans accents ni majuscules, pour un filtre tolérant.
 *
 * @param text Texte d'origine.
 * @returns Le texte replié.
 */
function fold(text: string): string {
	return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
}

/**
 * Résume les choix faits, dans l'ordre de la liste.
 *
 * @param options Choix proposés.
 * @param selected Valeurs choisies.
 * @returns Les textes à montrer et le nombre de choix non montrés.
 */
export function summarize(options: readonly CheckOption[], selected: readonly string[]): { shown: string[], hidden: number } {
	const chosen = options.filter((option) => selected.includes(option.value)).map((option) => option.short ?? option.label)

	return { shown: chosen.slice(0, SHOWN), hidden: Math.max(0, chosen.length - SHOWN) }
}

/**
 * Regroupe les choix par titre, après filtre ; l'ordre d'origine est gardé.
 *
 * @param options Choix proposés.
 * @param filter Texte cherché dans les choix, sans tenir compte des accents ni de la casse.
 * @returns Les groupes non vides.
 */
export function groupOptions(options: readonly CheckOption[], filter: string): CheckGroup[] {
	const wanted = fold(filter.trim())
	const groups = new Map<string, CheckOption[]>()
	for (const option of options) {
		if (wanted !== '' && !fold(option.label).includes(wanted)) {
			continue
		}
		const name = option.group ?? ''
		groups.set(name, [...groups.get(name) ?? [], option])
	}

	return [...groups].map(([name, list]) => ({ name, options: list }))
}

/**
 * Coche ou décoche un choix. La valeur exclusive remplace toutes les autres, et
 * tout autre choix l'efface.
 *
 * @param selected Valeurs choisies.
 * @param value Valeur cochée ou décochée.
 * @param exclusive Valeur exclusive, s'il y en a une.
 * @returns Les nouvelles valeurs choisies.
 */
export function toggleOption(selected: readonly string[], value: string, exclusive?: string): string[] {
	if (selected.includes(value)) {
		return selected.filter((entry) => entry !== value)
	}
	if (value === exclusive) {
		return [value]
	}

	return [...selected.filter((entry) => entry !== exclusive), value]
}
