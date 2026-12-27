<!--
	Catalogue du questionnaire d'engagement d'une organisation (engagement-3,
	11.05), sur sa fiche : réservé à son administrateur (administrateur
	d'instance ou chef de projet de l'organisation).

	Copie du catalogue initial donnée à la création de l'organisation ; ici on
	ajoute, masque, réordonne et modifie rubriques et questions (type de
	réponse, options, aide, ouverture au client, sous-module suggéré,
	condition d'affichage). Les réponses déjà données gardent leur libellé.
	Chaque formulaire s'ouvre à la demande, un seul à la fois.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	createQuestion,
	createSection,
	deleteQuestion,
	fetchCatalogue,
	moveItem,
	QUESTION_TYPES,
	SCOPE_MODULES,
	TEST_TYPES,
	updateQuestion,
	updateSection,
	type DisplayCondition,
	type Question,
	type QuestionInput,
	type QuestionType,
	type ScopeModule,
	type Section,
} from '../api/questionnaire'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Identifiant (ULID) de l'organisation. */
	tenantId: string
}>()

const { t } = useI18n()

const sections = ref<Section[]>([])
const loading = ref(true)
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)
/** Vrai quand le formulaire d'ajout d'une rubrique est ouvert. */
const adding = ref(false)
const newSectionTitle = ref('')

/** Formulaire d'une question (création ou modification) et d'une condition. */
interface QuestionForm {
	/** Rubrique de la question. */
	sectionId: number
	/** Question modifiée, ou null pour une création. */
	questionId: number | null
	label: string
	help: string
	answerType: QuestionType
	/** Une option par ligne : « valeur | libellé | sous-module ». */
	options: string
	clientEditable: boolean
	suggests: ScopeModule | ''
	conditionMode: 'none' | 'question' | 'test_type'
	conditionQuestion: number | null
	/** Valeurs attendues, séparées par des virgules. */
	conditionValues: string
	conditionTypes: string[]
}

const form = ref<QuestionForm | null>(null)

/** Rubrique dont la condition est en cours de modification. */
const sectionForm = ref<{ sectionId: number, title: string, mode: 'none' | 'question' | 'test_type', question: number | null, values: string, types: string[] } | null>(null)

/** Vrai si l'erreur vient d'un formulaire : elle s'affiche alors avec lui, sinon en haut du cadre. */
const refused = ref(false)

/** Referme le formulaire ouvert et oublie la saisie. */
function closeForms(): void {
	form.value = null
	sectionForm.value = null
	adding.value = false
	newSectionTitle.value = ''
	error.value = null
	refused.value = false
}

/** Ouvre le formulaire d'ajout d'une rubrique. */
function openNewSection(): void {
	closeForms()
	message.value = null
	adding.value = true
}

/** Toutes les questions du catalogue, pour choisir celle d'une condition. */
const allQuestions = computed(() => sections.value.flatMap((section) => section.questions.map((question) => ({ ...question, sectionTitle: section.title }))))

/**
 * Valeurs possibles d'une question citée par une condition (aide à la saisie).
 *
 * @param questionId Question citée.
 * @returns Les valeurs, séparées par des virgules.
 */
function possibleValues(questionId: number | null): string {
	const question = allQuestions.value.find((entry) => entry.id === questionId)
	if (question === undefined) {
		return ''
	}
	if (question.answer_type === 'yes_no') {
		return 'yes, no'
	}

	return question.options.map((option) => option.value).join(', ')
}

/**
 * Message d'une erreur de l'API.
 *
 * @param caught Erreur levée.
 * @returns Le message à afficher.
 */
function failure(caught: unknown): string {
	return caught instanceof ApiError && caught.status === 422 ? caught.firstMessage() : t('auth.unexpected')
}

/**
 * Exécute une action, puis recharge le catalogue.
 *
 * @param action Action sur le catalogue.
 * @param fromForm Vrai si l'action est l'envoi d'un formulaire.
 * @returns Vrai si l'action a réussi.
 */
async function run(action: () => Promise<unknown>, fromForm = false): Promise<boolean> {
	busy.value = true
	refused.value = false
	error.value = null
	message.value = null
	try {
		await action()
		sections.value = await fetchCatalogue(props.tenantId)
		message.value = t('common.saved')

		return true
	} catch (caught) {
		error.value = failure(caught)
		refused.value = fromForm

		return false
	} finally {
		busy.value = false
	}
}

/**
 * Condition saisie dans un formulaire.
 *
 * @param mode Type de condition.
 * @param question Question citée.
 * @param values Valeurs attendues, séparées par des virgules.
 * @param types Types de test.
 * @returns La condition, ou null.
 */
function conditionOf(mode: 'none' | 'question' | 'test_type', question: number | null, values: string, types: string[]): DisplayCondition | null {
	if (mode === 'question' && question !== null) {
		return { question, in: values.split(',').map((value) => value.trim()).filter((value) => value !== '') }
	}
	if (mode === 'test_type') {
		return { test_type: types }
	}

	return null
}

/**
 * Ouvre le formulaire d'une question.
 *
 * @param sectionId Rubrique.
 * @param question Question modifiée, ou null pour en ajouter une.
 */
function editQuestion(sectionId: number, question: Question | null): void {
	closeForms()
	message.value = null
	const condition = question?.condition ?? null
	form.value = {
		sectionId,
		questionId: question?.id ?? null,
		label: question?.label ?? '',
		help: question?.help ?? '',
		answerType: question?.answer_type ?? 'long_text',
		options: (question?.options ?? []).map((option) => [option.value, option.label, option.suggests ?? ''].join(' | ').replace(/ \| $/, '')).join('\n'),
		clientEditable: question?.client_editable ?? false,
		suggests: question?.suggests ?? '',
		conditionMode: condition === null ? 'none' : ('test_type' in condition ? 'test_type' : 'question'),
		conditionQuestion: condition !== null && 'question' in condition ? condition.question : null,
		conditionValues: condition !== null && 'in' in condition ? condition.in.join(', ') : '',
		conditionTypes: condition !== null && 'test_type' in condition ? [...condition.test_type] : [],
	}
}

/** Enregistre la question du formulaire. */
async function saveQuestion(): Promise<void> {
	const current = form.value
	if (current === null) {
		return
	}
	const input: QuestionInput = {
		label: current.label,
		help: current.help.trim() === '' ? null : current.help,
		answer_type: current.answerType,
		options: current.options.split('\n').map((line) => line.split('|').map((part) => part.trim())).filter(([value]) => value !== undefined && value !== '')
			.map(([value, label, suggests]) => ({ value: value as string, label: label || (value as string), suggests: (suggests || null) as ScopeModule | null })),
		client_editable: current.clientEditable,
		suggests: current.suggests === '' ? null : current.suggests,
		condition: conditionOf(current.conditionMode, current.conditionQuestion, current.conditionValues, current.conditionTypes),
	}
	const saved = await run(() => current.questionId === null ? createQuestion(current.sectionId, input) : updateQuestion(current.questionId, input), true)
	if (saved) {
		closeForms()
	}
}

/**
 * Ouvre le formulaire d'une rubrique (titre et condition d'affichage).
 *
 * @param section Rubrique.
 */
function editSection(section: Section): void {
	closeForms()
	message.value = null
	const condition = section.condition
	sectionForm.value = {
		sectionId: section.id,
		title: section.title,
		mode: condition === null ? 'none' : ('test_type' in condition ? 'test_type' : 'question'),
		question: condition !== null && 'question' in condition ? condition.question : null,
		values: condition !== null && 'in' in condition ? condition.in.join(', ') : '',
		types: condition !== null && 'test_type' in condition ? [...condition.test_type] : [],
	}
}

/** Enregistre la rubrique du formulaire. */
async function saveSection(): Promise<void> {
	const current = sectionForm.value
	if (current === null) {
		return
	}
	const saved = await run(() => updateSection(current.sectionId, {
		title: current.title,
		condition: conditionOf(current.mode, current.question, current.values, current.types),
	}), true)
	if (saved) {
		closeForms()
	}
}

/** Ajoute une rubrique en fin de catalogue. */
async function addSection(): Promise<void> {
	if (newSectionTitle.value.trim() === '') {
		return
	}
	if (await run(() => createSection(props.tenantId, newSectionTitle.value.trim()), true)) {
		closeForms()
	}
}

/**
 * Retire une question après confirmation.
 *
 * @param question Question retirée.
 */
async function removeQuestion(question: Question): Promise<void> {
	if (globalThis.confirm(t('catalogue.confirmDelete', { label: question.label }))) {
		await run(() => deleteQuestion(question.id))
	}
}

/**
 * Charge le catalogue de l'organisation.
 *
 * @param tenantId Identifiant de l'organisation.
 */
async function load(tenantId: string): Promise<void> {
	loading.value = true
	try {
		const received = await fetchCatalogue(tenantId)
		if (tenantId === props.tenantId) {
			sections.value = received
		}
	} catch (caught) {
		error.value = failure(caught)
	} finally {
		loading.value = false
	}
}

watch(() => props.tenantId, (tenantId) => {
	closeForms()
	void load(tenantId)
}, { immediate: true })
</script>

<template>
	<section
		class="panel"
		aria-labelledby="catalogue-titre"
	>
		<h3
			id="catalogue-titre"
			class="panel-title"
		>
			{{ t('catalogue.heading') }}
		</h3>
		<p>{{ t('catalogue.intro') }}</p>
		<p
			v-if="error && !refused"
			role="alert"
		>
			{{ error }}
		</p>
		<p
			v-if="message"
			role="status"
		>
			{{ message }}
		</p>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<template v-else>
			<details
				v-for="(section, sectionIndex) in sections"
				:key="section.id"
				class="catalogue-section"
			>
				<summary>
					{{ section.title }}
					<small>{{ t('catalogue.questionCount', section.questions.length) }}</small>
					<span
						v-if="section.hidden"
						class="tag tag-grey"
					>{{ t('catalogue.hidden') }}</span>
					<span
						v-if="section.condition"
						class="tag tag-blue"
					>{{ t('catalogue.conditional') }}</span>
				</summary>
				<div class="toolbar">
					<button
						type="button"
						class="quiet"
						:disabled="busy || sectionIndex === 0"
						:aria-label="t('catalogue.moveUpSection', { title: section.title })"
						@click="run(() => moveItem('section', section.id, 'up'))"
					>
						{{ t('catalogue.up') }}
					</button>
					<button
						type="button"
						class="quiet"
						:disabled="busy || sectionIndex === sections.length - 1"
						:aria-label="t('catalogue.moveDownSection', { title: section.title })"
						@click="run(() => moveItem('section', section.id, 'down'))"
					>
						{{ t('catalogue.down') }}
					</button>
					<button
						type="button"
						class="quiet"
						:disabled="busy"
						@click="run(() => updateSection(section.id, { hidden: !section.hidden }))"
					>
						{{ section.hidden ? t('catalogue.show') : t('catalogue.hide') }}
					</button>
					<button
						v-if="sectionForm?.sectionId !== section.id"
						type="button"
						class="quiet"
						:disabled="busy"
						@click="editSection(section)"
					>
						<ActionIcon name="edit" />{{ t('catalogue.editSection') }}
					</button>
				</div>

				<form
					v-if="sectionForm?.sectionId === section.id"
					v-focus-first
					@submit.prevent="saveSection"
				>
					<label :for="`rubrique-titre-${section.id}`">{{ t('catalogue.sectionTitle') }}</label>
					<input
						:id="`rubrique-titre-${section.id}`"
						v-model="sectionForm.title"
						type="text"
						maxlength="255"
						required
					>
					<label :for="`rubrique-condition-${section.id}`">{{ t('catalogue.condition') }}</label>
					<select
						:id="`rubrique-condition-${section.id}`"
						v-model="sectionForm.mode"
					>
						<option value="none">
							{{ t('catalogue.conditionNone') }}
						</option>
						<option value="question">
							{{ t('catalogue.conditionQuestion') }}
						</option>
						<option value="test_type">
							{{ t('catalogue.conditionTestType') }}
						</option>
					</select>
					<template v-if="sectionForm.mode === 'question'">
						<label :for="`rubrique-question-${section.id}`">{{ t('catalogue.citedQuestion') }}</label>
						<select
							:id="`rubrique-question-${section.id}`"
							v-model="sectionForm.question"
							required
						>
							<option
								v-for="question in allQuestions"
								:key="question.id"
								:value="question.id"
							>
								{{ question.sectionTitle }} — {{ question.label }}
							</option>
						</select>
						<label :for="`rubrique-valeurs-${section.id}`">{{ t('catalogue.expectedValues') }}</label>
						<input
							:id="`rubrique-valeurs-${section.id}`"
							v-model="sectionForm.values"
							type="text"
							required
						>
						<small>{{ t('catalogue.possibleValues', { values: possibleValues(sectionForm.question) }) }}</small>
					</template>
					<fieldset v-if="sectionForm.mode === 'test_type'">
						<legend>{{ t('catalogue.testTypes') }}</legend>
						<div class="checks">
							<label
								v-for="type in TEST_TYPES"
								:key="type"
							>
								<input
									v-model="sectionForm.types"
									type="checkbox"
									:value="type"
								>
								{{ t(`tests.types.${type}`) }}
							</label>
						</div>
					</fieldset>
					<p
						v-if="error && refused"
						role="alert"
					>
						{{ error }}
					</p>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="busy"
						>
							<ActionIcon
								name="save"
								:busy="busy"
							/>{{ t('common.save') }}
						</button>
						<button
							type="button"
							class="quiet"
							@click="closeForms"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>

				<ol>
					<li
						v-for="(question, questionIndex) in section.questions"
						:key="question.id"
					>
						{{ question.label }}
						<small>({{ t(`catalogue.types.${question.answer_type}`) }})</small>
						<span
							v-if="question.hidden"
							class="tag tag-grey"
						>{{ t('catalogue.hidden') }}</span>
						<span
							v-if="question.client_editable"
							class="tag tag-blue"
						>{{ t('questionnaire.clientEditable') }}</span>
						<span
							v-if="question.condition"
							class="tag tag-blue"
						>{{ t('catalogue.conditional') }}</span>
						<br>
						<button
							type="button"
							class="link-button"
							:disabled="busy || questionIndex === 0"
							:aria-label="t('catalogue.moveUp', { label: question.label })"
							@click="run(() => moveItem('question', question.id, 'up'))"
						>
							{{ t('catalogue.up') }}
						</button>
						<button
							type="button"
							class="link-button"
							:disabled="busy || questionIndex === section.questions.length - 1"
							:aria-label="t('catalogue.moveDown', { label: question.label })"
							@click="run(() => moveItem('question', question.id, 'down'))"
						>
							{{ t('catalogue.down') }}
						</button>
						<button
							type="button"
							class="link-button"
							:disabled="busy"
							:aria-label="t('catalogue.editFor', { label: question.label })"
							@click="editQuestion(section.id, question)"
						>
							{{ t('catalogue.edit') }}
						</button>
						<button
							type="button"
							class="link-button"
							:disabled="busy"
							:aria-label="(question.hidden ? t('catalogue.showFor') : t('catalogue.hideFor')).replace('{label}', question.label)"
							@click="run(() => updateQuestion(question.id, { hidden: !question.hidden }))"
						>
							{{ question.hidden ? t('catalogue.show') : t('catalogue.hide') }}
						</button>
						<button
							type="button"
							class="link-button"
							:disabled="busy"
							:aria-label="t('catalogue.deleteFor', { label: question.label })"
							@click="removeQuestion(question)"
						>
							{{ t('catalogue.delete') }}
						</button>
					</li>
				</ol>
				<button
					v-if="form?.sectionId !== section.id"
					type="button"
					class="quiet"
					:disabled="busy"
					@click="editQuestion(section.id, null)"
				>
					<ActionIcon name="create" />{{ t('catalogue.addQuestion') }}
				</button>

				<form
					v-if="form && form.sectionId === section.id"
					:key="form.questionId ?? 'nouvelle'"
					v-focus-first
					class="question-form"
					@submit.prevent="saveQuestion"
				>
					<label for="question-libelle">{{ t('catalogue.label') }}</label>
					<input
						id="question-libelle"
						v-model="form.label"
						type="text"
						maxlength="500"
						required
					>
					<label for="question-aide">{{ t('catalogue.help') }}</label>
					<textarea
						id="question-aide"
						v-model="form.help"
						rows="2"
						maxlength="2000"
					/>
					<label for="question-type">{{ t('catalogue.answerType') }}</label>
					<select
						id="question-type"
						v-model="form.answerType"
					>
						<option
							v-for="type in QUESTION_TYPES"
							:key="type"
							:value="type"
						>
							{{ t(`catalogue.types.${type}`) }}
						</option>
					</select>
					<template v-if="form.answerType === 'choice' || form.answerType === 'multi_choice'">
						<label for="question-options">{{ t('catalogue.options') }}</label>
						<textarea
							id="question-options"
							v-model="form.options"
							rows="4"
							aria-describedby="question-options-aide"
						/>
						<small id="question-options-aide">{{ t('catalogue.optionsHelp', { modules: SCOPE_MODULES.join(', ') }) }}</small>
					</template>
					<div class="checks">
						<label>
							<input
								v-model="form.clientEditable"
								type="checkbox"
							>
							{{ t('catalogue.clientEditable') }}
						</label>
					</div>
					<label for="question-suggestion">{{ t('catalogue.suggests') }}</label>
					<select
						id="question-suggestion"
						v-model="form.suggests"
					>
						<option value="">
							{{ t('catalogue.noSuggestion') }}
						</option>
						<option
							v-for="module in SCOPE_MODULES"
							:key="module"
							:value="module"
						>
							{{ t(`questionnaire.modules.${module}`) }}
						</option>
					</select>
					<label for="question-condition">{{ t('catalogue.condition') }}</label>
					<select
						id="question-condition"
						v-model="form.conditionMode"
					>
						<option value="none">
							{{ t('catalogue.conditionNone') }}
						</option>
						<option value="question">
							{{ t('catalogue.conditionQuestion') }}
						</option>
						<option value="test_type">
							{{ t('catalogue.conditionTestType') }}
						</option>
					</select>
					<template v-if="form.conditionMode === 'question'">
						<label for="question-citee">{{ t('catalogue.citedQuestion') }}</label>
						<select
							id="question-citee"
							v-model="form.conditionQuestion"
							required
						>
							<option
								v-for="question in allQuestions.filter((entry) => entry.id !== form?.questionId)"
								:key="question.id"
								:value="question.id"
							>
								{{ question.sectionTitle }} — {{ question.label }}
							</option>
						</select>
						<label for="question-valeurs">{{ t('catalogue.expectedValues') }}</label>
						<input
							id="question-valeurs"
							v-model="form.conditionValues"
							type="text"
							required
						>
						<small>{{ t('catalogue.possibleValues', { values: possibleValues(form.conditionQuestion) }) }}</small>
					</template>
					<fieldset v-if="form.conditionMode === 'test_type'">
						<legend>{{ t('catalogue.testTypes') }}</legend>
						<div class="checks">
							<label
								v-for="type in TEST_TYPES"
								:key="type"
							>
								<input
									v-model="form.conditionTypes"
									type="checkbox"
									:value="type"
								>
								{{ t(`tests.types.${type}`) }}
							</label>
						</div>
					</fieldset>
					<p
						v-if="error && refused"
						role="alert"
					>
						{{ error }}
					</p>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="busy"
						>
							<ActionIcon
								name="save"
								:busy="busy"
							/>{{ t('common.save') }}
						</button>
						<button
							type="button"
							class="quiet"
							@click="closeForms"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</form>
			</details>

			<button
				v-if="!adding"
				type="button"
				class="quiet"
				@click="openNewSection"
			>
				<ActionIcon name="create" />{{ t('catalogue.openSection') }}
			</button>
			<form
				v-else
				v-focus-first
				@submit.prevent="addSection"
			>
				<label for="nouvelle-rubrique">{{ t('catalogue.newSection') }}</label>
				<input
					id="nouvelle-rubrique"
					v-model="newSectionTitle"
					type="text"
					maxlength="255"
				>
				<p
					v-if="error && refused"
					role="alert"
				>
					{{ error }}
				</p>
				<div class="form-actions">
					<button
						type="submit"
						:disabled="busy || newSectionTitle.trim() === ''"
					>
						<ActionIcon
							name="create"
							:busy="busy"
						/>{{ t('catalogue.addSection') }}
					</button>
					<button
						type="button"
						class="quiet"
						@click="closeForms"
					>
						<ActionIcon name="cancel" />{{ t('common.cancel') }}
					</button>
				</div>
			</form>
		</template>
	</section>
</template>

<style scoped>
/* Rubrique ouverte : ses blocs respirent et se détachent de la rubrique suivante. */
.catalogue-section[open] {
	margin-block-end: 1lh;
}

.catalogue-section[open] > * + * {
	margin-block-start: 0.5lh;
}

/* Vue retire les blancs entre deux éléments : le badge se détache ici du nombre ou du type. */
:is(summary, li) > small + .tag {
	margin-inline-start: 1ch;
}

.question-form input[type='text'],
.question-form textarea {
	inline-size: 100%;
}
</style>
