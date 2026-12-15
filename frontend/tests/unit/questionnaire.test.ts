/**
 * Règles d'affichage du questionnaire d'engagement (engagement-3) : mêmes
 * règles que le serveur pendant la saisie (réponse citée, choix multiple,
 * type de test, chaîne de conditions, cycle).
 */
import { describe, expect, it } from 'vitest'
import type { AnswerValue, DisplayCondition, TestQuestion, TestSection } from '../../src/api/questionnaire'
import { isFilled, visibility } from '../../src/utils/questionnaire'

/**
 * Question minimale pour les tests.
 *
 * @param id Identifiant.
 * @param condition Condition d'affichage.
 * @returns La question.
 */
function question(id: number, condition: DisplayCondition | null = null): TestQuestion {
	return {
		id,
		section_id: 1,
		label: `Q${id}`,
		help: null,
		answer_type: 'yes_no',
		options: [],
		client_editable: false,
		condition,
		suggests: null,
		position: id,
		hidden: false,
		can_answer: true,
		answer: null,
	}
}

/**
 * Rubrique minimale pour les tests.
 *
 * @param id Identifiant.
 * @param questions Questions de la rubrique.
 * @param condition Condition d'affichage.
 * @returns La rubrique.
 */
function section(id: number, questions: TestQuestion[], condition: DisplayCondition | null = null): TestSection {
	return { id, title: `R${id}`, module: null, position: id, hidden: false, condition, questions }
}

const SECTIONS = [
	section(1, [question(1), question(2, { question: 1, in: ['yes'] }), question(3, { question: 2, in: ['yes'] })]),
	section(2, [question(4)], { question: 5, in: ['applications'] }),
	section(3, [question(5)]),
	section(4, [question(6)], { test_type: ['red_team'] }),
	section(5, [question(7, { question: 8, in: ['yes'] }), question(8, { question: 7, in: ['yes'] })]),
]

/**
 * Évaluateur pour des réponses données.
 *
 * @param answers Réponses par question.
 * @param testType Type du test.
 * @returns L'évaluateur.
 */
function evaluate(answers: [number, AnswerValue][], testType = 'grey_box'): ReturnType<typeof visibility> {
	return visibility(SECTIONS, testType, new Map(answers))
}

describe('visibility', () => {
	it('affiche une question selon la réponse citée, et masque en chaîne', () => {
		expect(evaluate([]).question(2)).toBe(false)
		expect(evaluate([[1, 'yes']]).question(2)).toBe(true)
		expect(evaluate([[1, 'yes'], [2, 'yes']]).question(3)).toBe(true)
		// Question 2 masquée : la 3 aussi, malgré une réponse restée enregistrée.
		expect(evaluate([[1, 'no'], [2, 'yes']]).question(3)).toBe(false)
	})

	it('affiche une rubrique si un choix multiple contient une valeur attendue', () => {
		expect(evaluate([[5, ['ip_ranges']]]).section(2)).toBe(false)
		expect(evaluate([[5, ['ip_ranges', 'applications']]]).section(2)).toBe(true)
		expect(evaluate([[5, ['applications']]]).question(4)).toBe(true)
	})

	it('affiche une rubrique selon le type de test', () => {
		expect(evaluate([]).section(4)).toBe(false)
		expect(evaluate([], 'red_team').question(6)).toBe(true)
	})

	it('masque les questions d’une condition circulaire', () => {
		const result = evaluate([[7, 'yes'], [8, 'yes']])
		expect(result.question(7)).toBe(false)
		expect(result.question(8)).toBe(false)
	})
})

describe('isFilled', () => {
	it('ignore les valeurs vides', () => {
		expect([null, undefined, '', false, []].map((value) => isFilled(value as AnswerValue))).toEqual([false, false, false, false, false])
		expect([0, 'non', ['a'], true].map((value) => isFilled(value))).toEqual([true, true, true, true])
	})
})
