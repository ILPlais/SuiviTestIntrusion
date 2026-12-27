<!--
	Questionnaire d'engagement d'un test (engagement-3, 11.05, maquette 03 de
	15.01) : thèmes avec leur avancement, questions du thème choisi selon
	leurs conditions d'affichage, enregistrement par thème.

	- Le chef de projet (ou l'administrateur) répond à tout et relit ; le
	  client final remplit les questions ouvertes au client ; les testeurs
	  lisent.
	- Bandeau « Sous-modules du périmètre proposés » : indicatif, rien n'est
	  activé (décision de Lionel).
	- Les réponses à des questions retirées depuis restent affichées, avec
	  leur libellé au moment de la réponse.

	Onglets (engagement-6) : « Questionnaire » et « Méthodologies »
	(catalogue de 11.13, correspondance des phases), tenues par l'équipe du
	test ; le test vient du gabarit TestLayout (TEST_CONTEXT).
-->
<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { TEST_CONTEXT } from '../api/testContext'
import TestMethodologies from '../components/TestMethodologies.vue'
import {
	fetchQuestionnaire,
	saveAnswers,
	type AnswerValue,
	type TestQuestion,
	type TestQuestionnaire,
	type TestSection,
} from '../api/questionnaire'
import ActionIcon from '../components/ActionIcon.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import NfIcon from '../components/NfIcon.vue'
import { formatDateTime } from '../utils/dates'
import { isFilled, visibility } from '../utils/questionnaire'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t, locale } = useI18n()
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

/** Onglets de l'écran d'engagement. */
const TABS = ['questionnaire', 'methodologies'] as const

const tab = ref<typeof TABS[number]>('questionnaire')
/**
 * Onglets déjà ouverts : leur panneau, monté à la première ouverture (Mermaid
 * et les données ne sont chargés qu'à la demande), reste ensuite monté, si
 * bien qu'une saisie non enregistrée survit au passage par un autre onglet.
 */
const opened = ref(new Set<typeof TABS[number]>([tab.value]))

/**
 * Affiche un onglet et le retient comme ouvert.
 *
 * @param name Onglet choisi.
 */
function selectTab(name: typeof TABS[number]): void {
	tab.value = name
	opened.value.add(name)
}
const questionnaire = ref<TestQuestionnaire | null>(null)
const values = ref<Record<number, AnswerValue>>({})
const current = ref<number | null>(null)
const loading = ref(true)
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

/**
 * Valeurs saisies, initialisées depuis les réponses enregistrées.
 *
 * @param received Questionnaire reçu.
 * @returns Valeur par question.
 */
function initialValues(received: TestQuestionnaire): Record<number, AnswerValue> {
	const initial: Record<number, AnswerValue> = {}
	for (const section of received.sections) {
		for (const question of section.questions) {
			initial[question.id] = question.answer?.value ?? (question.answer_type === 'multi_choice' ? [] : null)
		}
	}

	return initial
}

/** Évaluateur de visibilité pour les valeurs en cours de saisie. */
const visible = computed(() => {
	const received = questionnaire.value

	return received === null
		? null
		: visibility(received.sections, received.test_type, new Map(Object.entries(values.value).map(([key, value]) => [Number(key), value])))
})

/** Thèmes affichés pour ce test. */
const sections = computed<TestSection[]>(() => questionnaire.value?.sections.filter((section) => visible.value?.section(section.id) === true) ?? [])

/**
 * Questions affichées d'un thème.
 *
 * @param section Thème.
 * @returns Les questions dont la condition est remplie.
 */
function shownQuestions(section: TestSection): TestQuestion[] {
	return section.questions.filter((question) => visible.value?.question(question.id) === true)
}

/**
 * Avancement d'un thème : questions affichées répondues sur affichées.
 *
 * @param section Thème.
 * @returns Réponses et total.
 */
function sectionProgress(section: TestSection): { answered: number, total: number } {
	const shown = shownQuestions(section)

	return { answered: shown.filter((question) => isFilled(values.value[question.id])).length, total: shown.length }
}

/** Avancement global, recalculé pendant la saisie. */
const progress = computed(() => sections.value.reduce((sum, section) => {
	const part = sectionProgress(section)

	return { answered: sum.answered + part.answered, total: sum.total + part.total }
}, { answered: 0, total: 0 }))

/** Thème affiché à droite. */
const section = computed(() => sections.value.find((entry) => entry.id === current.value) ?? sections.value[0] ?? null)

/** Thème suivant, pour le bouton « Thème suivant ». */
const nextSection = computed(() => {
	const index = sections.value.findIndex((entry) => entry.id === section.value?.id)

	return index >= 0 ? sections.value[index + 1] ?? null : null
})

/** Dernière réponse enregistrée du thème : auteur et heure. */
const lastSaved = computed(() => {
	const answers = (section.value?.questions ?? []).map((question) => question.answer).filter((answer) => answer !== null)

	return answers.sort((a, b) => b.updated_at.localeCompare(a.updated_at))[0] ?? null
})

/** Vrai si l'utilisateur peut répondre à au moins une question du thème. */
const canAnswerSection = computed(() => section.value?.questions.some((question) => question.can_answer) === true)

/**
 * Charge le questionnaire du test.
 *
 * @param id Identifiant du test.
 */
async function load(id: string): Promise<void> {
	loading.value = true
	error.value = null
	try {
		const received = await fetchQuestionnaire(id)
		if (id === props.id) {
			questionnaire.value = received
			values.value = initialValues(received)
		}
	} catch (caught) {
		if (id === props.id) {
			error.value = caught instanceof ApiError && caught.status === 403 ? t('questionnaire.forbidden') : t('auth.unexpected')
		}
	} finally {
		if (id === props.id) {
			loading.value = false
		}
	}
}

/**
 * Vrai si la valeur saisie diffère de la réponse enregistrée.
 *
 * @param question Question.
 * @returns Vrai si la réponse a changé.
 */
function changed(question: TestQuestion): boolean {
	const saved = question.answer?.value ?? null
	const value = values.value[question.id] ?? null

	return isFilled(saved) || isFilled(value) ? JSON.stringify(saved) !== JSON.stringify(value) : false
}

/**
 * Enregistre les réponses modifiées du thème, puis passe éventuellement au suivant.
 *
 * @param goNext Vrai pour afficher ensuite le thème suivant.
 */
async function save(goNext = false): Promise<void> {
	const shown = section.value
	if (shown === null) {
		return
	}
	const answers = new Map<number, AnswerValue>()
	for (const question of shown.questions) {
		if (question.can_answer && changed(question)) {
			const value = values.value[question.id] ?? null
			answers.set(question.id, isFilled(value) ? value : null)
		}
	}
	error.value = null
	message.value = null
	if (answers.size > 0) {
		busy.value = true
		try {
			const received = await saveAnswers(props.id, answers)
			questionnaire.value = received
			values.value = { ...values.value, ...initialValues(received) }
			message.value = t('common.saved')
		} catch (caught) {
			error.value = caught instanceof ApiError && caught.status === 422 ? caught.firstMessage() : t('auth.unexpected')
			return
		} finally {
			busy.value = false
		}
	}
	if (goNext && nextSection.value !== null) {
		current.value = nextSection.value.id
	}
}

/**
 * Texte saisi d'une question à réponse libre.
 *
 * @param questionId Question.
 * @returns Le texte, vide sans réponse.
 */
function textOf(questionId: number): string {
	const value = values.value[questionId]

	return typeof value === 'string' ? value : ''
}

/**
 * Coche ou décoche une option d'un choix multiple.
 *
 * @param question Question à choix multiple.
 * @param option Valeur de l'option.
 * @param checked Nouvel état.
 */
function toggle(question: TestQuestion, option: string, checked: boolean): void {
	const selected = Array.isArray(values.value[question.id]) ? values.value[question.id] as string[] : []
	values.value[question.id] = checked ? [...selected, option] : selected.filter((entry) => entry !== option)
}

/**
 * Valeur affichée d'une réponse archivée.
 *
 * @param value Valeur enregistrée.
 * @returns Le texte affiché.
 */
function displayValue(value: AnswerValue): string {
	if (Array.isArray(value)) {
		return value.join(', ')
	}
	if (typeof value === 'boolean') {
		return value ? t('questionnaire.yes') : t('questionnaire.no')
	}
	if (value === 'yes' || value === 'no') {
		return t(`questionnaire.${value}`)
	}

	return String(value ?? '')
}

watch(() => props.id, (id) => {
	questionnaire.value = null
	current.value = null
	void load(id)
}, { immediate: true })
</script>

<template>
	<div
		class="tabs"
		role="tablist"
		:aria-label="t('engagement.tabsLabel')"
	>
		<button
			v-for="name in TABS"
			:id="`engagement-onglet-${name}`"
			:key="name"
			type="button"
			role="tab"
			:aria-selected="tab === name"
			:aria-controls="`engagement-panneau-${name}`"
			@click="selectTab(name)"
		>
			{{ t(`engagement.tabs.${name}`) }}
		</button>
	</div>
	<div
		v-show="tab === 'questionnaire'"
		id="engagement-panneau-questionnaire"
		role="tabpanel"
		aria-labelledby="engagement-onglet-questionnaire"
	>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<p
			v-else-if="error && !questionnaire"
			role="alert"
		>
			{{ error }}
		</p>
		<template v-else-if="questionnaire">
			<h3 class="questionnaire-heading">
				{{ t('questionnaire.heading', progress) }}
			</h3>
			<p
				v-if="sections.length === 0"
				class="note"
			>
				{{ t('questionnaire.empty') }}
			</p>
			<div
				v-else
				class="questionnaire"
			>
				<section
					class="panel"
					aria-labelledby="themes-titre"
				>
					<h4
						id="themes-titre"
						class="panel-title"
					>
						{{ t('questionnaire.themes') }}
					</h4>
					<ul class="themes">
						<li
							v-for="entry in sections"
							:key="entry.id"
						>
							<button
								type="button"
								class="link-button"
								:aria-current="entry.id === section?.id ? 'step' : undefined"
								@click="current = entry.id"
							>
								<NfIcon :name="sectionProgress(entry).answered === sectionProgress(entry).total ? 'check' : 'in_progress'" />
								{{ entry.title }}
							</button>
							<span class="theme-count">{{ t('questionnaire.count', sectionProgress(entry)) }}</span>
						</li>
					</ul>
				</section>

				<section
					v-if="section"
					class="panel"
					aria-labelledby="theme-titre"
				>
					<h4
						id="theme-titre"
						class="panel-title"
					>
						{{ section.title }}
					</h4>
					<p v-if="!questionnaire.can_manage && canAnswerSection">
						<small>{{ t('questionnaire.clientNote') }}</small>
					</p>
					<form @submit.prevent="save(false)">
						<div
							v-for="question in shownQuestions(section)"
							:key="question.id"
							class="question"
						>
							<template v-if="question.answer_type === 'yes_no' || question.answer_type === 'choice' || question.answer_type === 'multi_choice'">
								<fieldset
									class="checks"
									:aria-describedby="question.help ? `aide-${question.id}` : undefined"
								>
									<legend>
										{{ question.label }}
										<span
											v-if="question.client_editable"
											class="tag tag-blue"
										>{{ t('questionnaire.clientEditable') }}</span>
									</legend>
									<template v-if="question.answer_type === 'yes_no'">
										<label
											v-for="choice in ['yes', 'no']"
											:key="choice"
										>
											<input
												v-model="values[question.id]"
												type="radio"
												:name="`question-${question.id}`"
												:value="choice"
												:disabled="!question.can_answer"
											>
											{{ t(`questionnaire.${choice}`) }}
										</label>
									</template>
									<template v-else-if="question.answer_type === 'choice'">
										<label
											v-for="option in question.options"
											:key="option.value"
										>
											<input
												v-model="values[question.id]"
												type="radio"
												:name="`question-${question.id}`"
												:value="option.value"
												:disabled="!question.can_answer"
											>
											{{ option.label }}
										</label>
									</template>
									<template v-else>
										<label
											v-for="option in question.options"
											:key="option.value"
										>
											<input
												type="checkbox"
												:checked="Array.isArray(values[question.id]) && (values[question.id] as string[]).includes(option.value)"
												:disabled="!question.can_answer"
												@change="toggle(question, option.value, ($event.target as HTMLInputElement).checked)"
											>
											{{ option.label }}
										</label>
									</template>
									<small
										v-if="question.help"
										:id="`aide-${question.id}`"
									>{{ question.help }}</small>
								</fieldset>
							</template>
							<template v-else-if="question.answer_type === 'acknowledgement'">
								<p
									v-if="question.help"
									:id="`aide-${question.id}`"
									class="disclaimer"
								>
									{{ question.help }}
								</p>
								<label>
									<input
										v-model="values[question.id]"
										type="checkbox"
										:disabled="!question.can_answer"
										:aria-describedby="question.help ? `aide-${question.id}` : undefined"
									>
									{{ question.label }}
								</label>
							</template>
							<template v-else>
								<label :for="`question-${question.id}`">
									{{ question.label }}
									<span
										v-if="question.client_editable"
										class="tag tag-blue"
									>{{ t('questionnaire.clientEditable') }}</span>
								</label>
								<textarea
									v-if="question.answer_type === 'long_text'"
									:id="`question-${question.id}`"
									:value="textOf(question.id)"
									rows="3"
									maxlength="10000"
									:placeholder="t('questionnaire.placeholder')"
									:disabled="!question.can_answer"
									:aria-describedby="question.help ? `aide-${question.id}` : undefined"
									@input="values[question.id] = ($event.target as HTMLTextAreaElement).value"
								/>
								<input
									v-else-if="question.answer_type === 'number'"
									:id="`question-${question.id}`"
									v-model.number="values[question.id]"
									type="number"
									min="0"
									:disabled="!question.can_answer"
									:aria-describedby="question.help ? `aide-${question.id}` : undefined"
								>
								<input
									v-else
									:id="`question-${question.id}`"
									:value="textOf(question.id)"
									type="text"
									maxlength="1000"
									:placeholder="t('questionnaire.placeholder')"
									:disabled="!question.can_answer"
									:aria-describedby="question.help ? `aide-${question.id}` : undefined"
									@input="values[question.id] = ($event.target as HTMLInputElement).value"
								>
								<small
									v-if="question.help"
									:id="`aide-${question.id}`"
								>{{ question.help }}</small>
							</template>
						</div>
						<p
							v-if="error"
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
						<div
							v-if="canAnswerSection"
							class="form-actions"
						>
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
								v-if="nextSection"
								type="button"
								class="quiet"
								:disabled="busy"
								@click="save(true)"
							>
								{{ t('questionnaire.next', { title: nextSection.title }) }}
							</button>
						</div>
						<button
							v-else-if="nextSection"
							type="button"
							class="quiet"
							@click="current = nextSection.id"
						>
							{{ t('questionnaire.next', { title: nextSection.title }) }}
						</button>
						<p v-if="lastSaved">
							<small>{{ t('questionnaire.lastSaved', { name: lastSaved.answered_by ?? t('questionnaire.unknownAuthor'), date: formatDateTime(lastSaved.updated_at, locale) }) }}</small>
						</p>
					</form>
				</section>
			</div>

			<section
				v-if="questionnaire.suggestions.length > 0"
				class="panel"
				aria-labelledby="suggestions-titre"
			>
				<h4
					id="suggestions-titre"
					class="panel-title"
				>
					{{ t('questionnaire.suggestions.heading') }}
				</h4>
				<p>{{ t('questionnaire.suggestions.intro') }}</p>
				<ul>
					<li
						v-for="suggestion in questionnaire.suggestions"
						:key="suggestion.module"
					>
						<strong>{{ t(`questionnaire.modules.${suggestion.module}`) }}</strong>
						<small>{{ t('questionnaire.suggestions.reasons', { reasons: suggestion.reasons.join(' » ; « ') }) }}</small>
					</li>
				</ul>
			</section>

			<section
				v-if="questionnaire.archived.length > 0"
				class="panel"
				aria-labelledby="archives-titre"
			>
				<h4
					id="archives-titre"
					class="panel-title"
				>
					{{ t('questionnaire.archived') }}
				</h4>
				<dl>
					<template
						v-for="(entry, index) in questionnaire.archived"
						:key="index"
					>
						<dt>{{ entry.section_title }} — {{ entry.question_label }}</dt>
						<dd>{{ displayValue(entry.value) }}</dd>
					</template>
				</dl>
			</section>

			<p class="note questionnaire-validation">
				<small>{{ t('questionnaire.validation') }}</small>
			</p>
		</template>
	</div>
	<div
		v-if="opened.has('methodologies')"
		v-show="tab === 'methodologies'"
		id="engagement-panneau-methodologies"
		role="tabpanel"
		aria-labelledby="engagement-onglet-methodologies"
	>
		<TestMethodologies
			v-if="test"
			:test-id="id"
			:phases="test.phases"
			:can-manage="test.can_manage_scope"
		/>
	</div>
</template>

<style scoped>
.questionnaire {
	display: grid;
	grid-template-columns: minmax(14rem, 1fr) 2fr;
	gap: 1rem;
	align-items: start;
}

@media (width < 60rem) {
	.questionnaire {
		grid-template-columns: 1fr;
	}
}

.themes {
	list-style: none;
	padding: 0;
}

.themes li {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 1ch;
	padding: 0.25lh 1ch;
	border-block-end: 1px solid var(--surface1);
}

/* Le tiret de liste de WebTUI ferait double emploi avec l'icône d'avancement. */
.themes li::before {
	content: none;
}

/* Thème ouvert, comme l'entrée courante du menu du test. */
.themes li:has([aria-current='step']) {
	background: var(--surface0);
	color: var(--foreground0);
	font-weight: var(--font-weight-bold);
}

.theme-count {
	white-space: nowrap;
}

.questionnaire-validation {
	margin-block-start: 1lh;
}

/* Une question prend la largeur du cadre, quelle que soit la longueur de son texte. */
.question {
	align-self: stretch;
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
	min-width: 0;
	margin-block-end: 1rem;
}

.question textarea,
.question input[type='text'] {
	inline-size: 100%;
}

/*
 * Question à choix (maquette 03) : son texte en gras au-dessus, comme celui
 * d'une question libre, et ses choix en ligne, sans cadre dans le cadre du thème.
 */
.question fieldset {
	border: none;
	padding: 0;
}

.question legend {
	padding: 0;
	font-weight: var(--font-weight-bold);
}

/* L'aide passe sous les choix. */
.question fieldset small {
	flex-basis: 100%;
}

.disclaimer {
	white-space: pre-wrap;
}
</style>
