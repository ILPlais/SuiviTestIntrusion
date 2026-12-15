/**
 * Règles d'affichage du questionnaire d'engagement (engagement-3), appliquées
 * pendant la saisie : mêmes règles que le serveur (App\Engagement\QuestionnaireState).
 *
 * Une condition cite une question (affichée si sa réponse vaut, ou contient,
 * l'une des valeurs) ou des types de test ; une question dont la condition
 * cite une question masquée est masquée à son tour ; une condition
 * circulaire masque l'élément.
 */
import type { AnswerValue, DisplayCondition, TestSection } from '../api/questionnaire'

/**
 * Vrai si une valeur compte comme une réponse.
 *
 * @param value Valeur saisie.
 * @returns Vrai si la valeur n'est ni vide ni absente.
 */
export function isFilled(value: AnswerValue | undefined): boolean {
	return !(value === null || value === undefined || value === '' || value === false || (Array.isArray(value) && value.length === 0))
}

/** Évaluateur de visibilité d'un questionnaire pour des réponses données. */
export interface Visibility {
	/** Vrai si la rubrique s'affiche. */
	section: (id: number) => boolean
	/** Vrai si la question (et sa rubrique) s'affiche. */
	question: (id: number) => boolean
}

/**
 * Prépare l'évaluation de la visibilité des rubriques et des questions.
 *
 * @param sections Rubriques du questionnaire du test.
 * @param testType Type du test.
 * @param values Réponses en cours de saisie, par question.
 * @returns L'évaluateur.
 */
export function visibility(sections: TestSection[], testType: string, values: Map<number, AnswerValue>): Visibility {
	const sectionConditions = new Map(sections.map((section) => [section.id, section.condition]))
	const questionConditions = new Map<number, { section: number, condition: DisplayCondition | null }>()
	for (const section of sections) {
		for (const question of section.questions) {
			questionConditions.set(question.id, { section: section.id, condition: question.condition })
		}
	}
	const memo = new Map<string, boolean>()

	/**
	 * Évalue une condition, avec mémoire et garde contre les cycles.
	 *
	 * @param key Élément (« s12 », « q40 »).
	 * @param condition Condition de l'élément.
	 * @returns Vrai si l'élément s'affiche.
	 */
	function resolve(key: string, condition: DisplayCondition | null): boolean {
		const known = memo.get(key)
		if (known !== undefined) {
			return known
		}
		memo.set(key, false)
		const result = evaluate(condition)
		memo.set(key, result)

		return result
	}

	/**
	 * Évalue une condition d'affichage.
	 *
	 * @param condition Condition (null : toujours affiché).
	 * @returns Vrai si la condition est remplie.
	 */
	function evaluate(condition: DisplayCondition | null): boolean {
		if (condition === null) {
			return true
		}
		if ('test_type' in condition) {
			return condition.test_type.includes(testType)
		}
		if (!question(condition.question)) {
			return false
		}
		const value = values.get(condition.question)
		if (Array.isArray(value)) {
			return value.some((entry) => condition.in.includes(entry))
		}

		return isFilled(value) && condition.in.includes(typeof value === 'boolean' ? (value ? 'yes' : 'no') : String(value))
	}

	/**
	 * Vrai si la rubrique s'affiche.
	 *
	 * @param id Rubrique.
	 * @returns Vrai si elle s'affiche.
	 */
	function section(id: number): boolean {
		return sectionConditions.has(id) && resolve(`s${id}`, sectionConditions.get(id) ?? null)
	}

	/**
	 * Vrai si la question s'affiche.
	 *
	 * @param id Question.
	 * @returns Vrai si elle et sa rubrique s'affichent.
	 */
	function question(id: number): boolean {
		const entry = questionConditions.get(id)

		return entry !== undefined && section(entry.section) && resolve(`q${id}`, entry.condition)
	}

	return { section, question }
}
