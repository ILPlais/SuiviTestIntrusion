/**
 * Questionnaire d'engagement (engagement-3, 11.05) : catalogue de
 * l'organisation (rubriques et questions modifiables par son administrateur)
 * et réponses d'un test.
 *
 * Le client final remplit les questions ouvertes au client, le chef de
 * projet toutes ; les testeurs lisent. Les sous-modules suggérés sont un
 * bandeau indicatif : rien n'est activé.
 */
import { deleteJson, getJson, patchJson, postJson, putJson } from './client'

/** Type de réponse d'une question. */
export type QuestionType = 'text' | 'long_text' | 'yes_no' | 'choice' | 'multi_choice' | 'number' | 'acknowledgement'

/** Types de réponse, dans l'ordre du formulaire du catalogue. */
export const QUESTION_TYPES: QuestionType[] = ['text', 'long_text', 'yes_no', 'choice', 'multi_choice', 'number', 'acknowledgement']

/** Sous-module du périmètre suggéré par une réponse. */
export type ScopeModule = 'network' | 'applications' | 'cloud' | 'physical' | 'radio' | 'social'

/** Sous-modules, dans l'ordre d'affichage. */
export const SCOPE_MODULES: ScopeModule[] = ['network', 'applications', 'cloud', 'physical', 'radio', 'social']

/** Types de test (condition d'affichage d'une rubrique). */
export const TEST_TYPES = ['red_team', 'black_box', 'grey_box', 'white_box'] as const

/** Option d'une question à choix. */
export interface QuestionOption {
	value: string
	label: string
	suggests?: ScopeModule | null
}

/** Condition d'affichage : réponse d'une question, ou type de test. */
export type DisplayCondition = { question: number, in: string[] } | { test_type: string[] }

/** Question du catalogue. */
export interface Question {
	id: number
	section_id: number
	label: string
	help: string | null
	answer_type: QuestionType
	options: QuestionOption[]
	client_editable: boolean
	condition: DisplayCondition | null
	suggests: ScopeModule | null
	position: number
	hidden: boolean
}

/** Rubrique du catalogue. */
export interface Section {
	id: number
	title: string
	module: ScopeModule | null
	position: number
	hidden: boolean
	condition: DisplayCondition | null
	questions: Question[]
}

/** Valeur d'une réponse (selon le type de la question). */
export type AnswerValue = string | string[] | number | boolean | null

/** Réponse enregistrée. */
export interface Answer {
	value: AnswerValue
	answered_by: string | null
	updated_at: string
}

/** Question du questionnaire d'un test, avec sa réponse. */
export interface TestQuestion extends Question {
	can_answer: boolean
	answer: Answer | null
}

/** Rubrique du questionnaire d'un test. */
export interface TestSection extends Omit<Section, 'questions'> {
	questions: TestQuestion[]
}

/** Questionnaire d'un test. */
export interface TestQuestionnaire {
	test_type: string
	can_manage: boolean
	sections: TestSection[]
	progress: { answered: number, total: number }
	suggestions: { module: ScopeModule, reasons: string[] }[]
	/** Réponses à des questions retirées ou masquées depuis, libellés figés. */
	archived: (Answer & { section_title: string, question_label: string })[]
}

/**
 * Questionnaire d'un test.
 *
 * @param testId Identifiant (ULID) du test.
 * @returns Le questionnaire et ses réponses.
 */
export async function fetchQuestionnaire(testId: string): Promise<TestQuestionnaire> {
	return (await getJson<{ data: TestQuestionnaire }>(`/tests/${encodeURIComponent(testId)}/questionnaire`)).data
}

/**
 * Enregistre des réponses ; une valeur vide retire la réponse.
 *
 * @param testId Identifiant du test.
 * @param answers Valeur par question.
 * @returns Le questionnaire à jour (avancement, suggestions).
 */
export async function saveAnswers(testId: string, answers: Map<number, AnswerValue>): Promise<TestQuestionnaire> {
	return (await putJson<{ data: TestQuestionnaire }>(`/tests/${encodeURIComponent(testId)}/questionnaire`, {
		answers: [...answers].map(([questionId, value]) => ({ question_id: questionId, value })),
	})).data
}

/**
 * Catalogue de l'organisation, éléments masqués compris.
 *
 * @param tenantId Identifiant de l'organisation.
 * @returns Les rubriques et leurs questions.
 */
export async function fetchCatalogue(tenantId: string): Promise<Section[]> {
	return (await getJson<{ data: Section[] }>(`/tenants/${encodeURIComponent(tenantId)}/questionnaire`)).data
}

/**
 * Ajoute une rubrique en fin de catalogue.
 *
 * @param tenantId Identifiant de l'organisation.
 * @param title Titre de la rubrique.
 * @returns La rubrique créée.
 */
export async function createSection(tenantId: string, title: string): Promise<Section> {
	return (await postJson<{ data: Section }>(`/tenants/${encodeURIComponent(tenantId)}/questionnaire/sections`, { title })).data
}

/**
 * Modifie une rubrique.
 *
 * @param sectionId Rubrique.
 * @param changes Champs modifiés.
 * @returns La rubrique à jour.
 */
export async function updateSection(sectionId: number, changes: Partial<Pick<Section, 'title' | 'hidden' | 'condition' | 'module'>>): Promise<Section> {
	return (await patchJson<{ data: Section }>(`/questionnaire-sections/${sectionId}`, changes)).data
}

/** Champs saisis d'une question. */
export type QuestionInput = Pick<Question, 'label' | 'help' | 'answer_type' | 'options' | 'client_editable' | 'condition' | 'suggests'> & { hidden?: boolean }

/**
 * Ajoute une question en fin de rubrique.
 *
 * @param sectionId Rubrique.
 * @param input Question saisie.
 * @returns La question créée.
 */
export async function createQuestion(sectionId: number, input: QuestionInput): Promise<Question> {
	return (await postJson<{ data: Question }>(`/questionnaire-sections/${sectionId}/questions`, input)).data
}

/**
 * Modifie une question ; les réponses déjà données gardent leur libellé.
 *
 * @param questionId Question.
 * @param changes Champs modifiés.
 * @returns La question à jour.
 */
export async function updateQuestion(questionId: number, changes: Partial<QuestionInput>): Promise<Question> {
	return (await patchJson<{ data: Question }>(`/questionnaire-questions/${questionId}`, changes)).data
}

/**
 * Retire une question du catalogue.
 *
 * @param questionId Question.
 */
export async function deleteQuestion(questionId: number): Promise<void> {
	await deleteJson(`/questionnaire-questions/${questionId}`)
}

/**
 * Déplace une rubrique ou une question d'un rang.
 *
 * @param kind « section » ou « question ».
 * @param id Élément déplacé.
 * @param direction « up » ou « down ».
 */
export async function moveItem(kind: 'section' | 'question', id: number, direction: 'up' | 'down'): Promise<void> {
	await postJson(`/questionnaire-${kind}s/${id}/move`, { direction })
}
