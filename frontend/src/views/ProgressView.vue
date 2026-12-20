<!--
	Déroulement d'un test (maquette 05 de 15.01, 11.08) : onglet des objectifs
	(engagement-6) puis un onglet par phase active, avec ses tâches achevées sur
	ses tâches (deroulement-1). Un onglet est monté à sa première ouverture, puis
	gardé.

	Le chef de projet découpe le test : il désactive les phases dont le test n'a
	pas besoin et en ajoute (formulaire « Phases du test ») ; une phase qui
	contient des tâches ou des vulnérabilités reste active (refus de l'API,
	affiché). L'équipe du test déclare les tâches.

	Le test vient du gabarit TestLayout (TEST_CONTEXT), rechargé après un
	changement des phases pour que les autres écrans (vulnérabilités,
	documents) voient les mêmes.
-->
<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { createPhase, fetchPhases, phaseLabel, updatePhase, type TestPhase } from '../api/tasks'
import { TEST_CONTEXT } from '../api/testContext'
import ActionIcon from '../components/ActionIcon.vue'
import LoadingThrobber from '../components/LoadingThrobber.vue'
import PhaseTasks from '../components/PhaseTasks.vue'
import TestObjectives from '../components/TestObjectives.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	id: string
}>()

const { t } = useI18n()
const context = inject(TEST_CONTEXT, null)
const test = computed(() => context?.test.value ?? null)

/** Onglet des objectifs ; les autres onglets portent l'identifiant de leur phase. */
const OBJECTIVES = 'objectives'

const phases = ref<TestPhase[]>([])
const tab = ref<string>(OBJECTIVES)
/** Onglets déjà ouverts : montés une fois, puis gardés (v-show). */
const opened = ref(new Set<string>([OBJECTIVES]))
const objectiveCount = ref<number | null>(null)

/** Phases cochées comme actives dans le formulaire du chef de projet. */
const activeChoice = ref<string[]>([])
const newPhase = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

const activePhases = computed(() => phases.value.filter((phase) => phase.active))
const canManagePhases = computed(() => phases.value.some((phase) => phase.can_manage))

/**
 * Libellé de l'onglet des objectifs, avec leur nombre une fois connu.
 *
 * @returns Le libellé affiché.
 */
function objectivesLabel(): string {
	return objectiveCount.value === null
		? t('progress.tabs.objectives')
		: t('progress.tabWithCount', { label: t('progress.tabs.objectives'), count: objectiveCount.value })
}

/**
 * Libellé de l'onglet d'une phase : rang, nom, tâches achevées sur tâches.
 *
 * @param phase Phase de l'onglet.
 * @returns Le libellé affiché.
 */
function phaseTabLabel(phase: TestPhase): string {
	return t('progress.phaseTab', { position: phase.position, name: phaseLabel(phase, t), closed: phase.closed_task_count, total: phase.task_count })
}

/**
 * Ouvre un onglet, monté à sa première ouverture.
 *
 * @param name Onglet des objectifs ou identifiant d'une phase.
 */
function selectTab(name: string): void {
	tab.value = name
	opened.value.add(name)
}

/**
 * Charge les phases du test et leurs compteurs.
 *
 * @param testId Identifiant du test.
 */
async function loadPhases(testId: string): Promise<void> {
	try {
		const received = await fetchPhases(testId)
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.id) {
			phases.value = received
			activeChoice.value = received.filter((phase) => phase.active).map((phase) => phase.id)
		}
	} catch {
		error.value = t('auth.unexpected')
	}
}

/**
 * Exécute une écriture sur les phases, annonce son résultat puis relit les
 * phases et le test.
 *
 * @param change Appel à l'API.
 * @param done Message annoncé en cas de succès.
 * @returns Vrai si l'écriture a réussi.
 */
async function write(change: () => Promise<unknown>, done: string): Promise<boolean> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		await change()
		message.value = done

		return true
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')

		return false
	} finally {
		busy.value = false
		await loadPhases(props.id)
		await context?.refresh()
	}
}

/** Enregistre l'activation des phases, une phase modifiée après l'autre. */
async function savePhases(): Promise<void> {
	const changed = phases.value.filter((phase) => phase.active !== activeChoice.value.includes(phase.id))
	await write(async () => {
		for (const phase of changed) {
			await updatePhase(phase.id, { active: activeChoice.value.includes(phase.id) })
		}
	}, t('progress.phases.saved'))
}

/** Ajoute une phase au test, après les autres. */
async function addPhase(): Promise<void> {
	if (await write(() => createPhase(props.id, newPhase.value.trim()), t('progress.phases.added'))) {
		newPhase.value = ''
	}
}

watch(() => props.id, (id) => {
	phases.value = []
	tab.value = OBJECTIVES
	opened.value = new Set([OBJECTIVES])
	objectiveCount.value = null
	error.value = null
	message.value = null
	void loadPhases(id)
}, { immediate: true })

// Une phase désactivée perd son onglet : retour aux objectifs.
watch(activePhases, (active) => {
	if (tab.value !== OBJECTIVES && !active.some((phase) => phase.id === tab.value)) {
		tab.value = OBJECTIVES
	}
})
</script>

<template>
	<LoadingThrobber
		v-if="!test"
		:label="t('common.loading')"
	/>
	<template v-else>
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
			v-if="canManagePhases"
			class="grid-2"
		>
			<form
				class="toolbar"
				@submit.prevent="savePhases"
			>
				<fieldset class="checks">
					<legend>{{ t('progress.phases.legend') }}</legend>
					<label
						v-for="phase in phases"
						:key="phase.id"
					>
						<input
							v-model="activeChoice"
							type="checkbox"
							:value="phase.id"
						> {{ phase.position }}. {{ phaseLabel(phase, t) }}
					</label>
				</fieldset>
				<button
					type="submit"
					:disabled="busy"
				>
					<ActionIcon
						name="save"
						:busy="busy"
					/>{{ t('progress.phases.save') }}
				</button>
			</form>
			<form
				class="toolbar"
				@submit.prevent="addPhase"
			>
				<label for="nouvelle-phase">{{ t('progress.phases.newName') }}</label>
				<input
					id="nouvelle-phase"
					v-model="newPhase"
					required
					maxlength="100"
				>
				<button
					type="submit"
					:disabled="busy"
				>
					<ActionIcon name="create" />{{ t('progress.phases.add') }}
				</button>
			</form>
		</div>
		<div
			class="tabs"
			role="tablist"
			:aria-label="t('progress.tabsLabel')"
		>
			<button
				id="deroulement-onglet-objectives"
				type="button"
				role="tab"
				:aria-selected="tab === OBJECTIVES"
				aria-controls="deroulement-panneau-objectives"
				@click="selectTab(OBJECTIVES)"
			>
				{{ objectivesLabel() }}
			</button>
			<button
				v-for="phase in activePhases"
				:id="`deroulement-onglet-${phase.id}`"
				:key="phase.id"
				type="button"
				role="tab"
				:aria-selected="tab === phase.id"
				:aria-controls="`deroulement-panneau-${phase.id}`"
				@click="selectTab(phase.id)"
			>
				{{ phaseTabLabel(phase) }}
			</button>
		</div>
		<div
			v-show="tab === OBJECTIVES"
			id="deroulement-panneau-objectives"
			role="tabpanel"
			aria-labelledby="deroulement-onglet-objectives"
		>
			<TestObjectives
				:test-id="id"
				:can-manage="test.can_manage_scope"
				@count="objectiveCount = $event"
			/>
		</div>
		<template
			v-for="phase in activePhases"
			:key="phase.id"
		>
			<div
				v-if="opened.has(phase.id)"
				v-show="tab === phase.id"
				:id="`deroulement-panneau-${phase.id}`"
				role="tabpanel"
				:aria-labelledby="`deroulement-onglet-${phase.id}`"
			>
				<PhaseTasks
					:test-id="id"
					:phase="phase"
					:can-manage="test.can_manage_scope"
					@changed="loadPhases(id)"
				/>
			</div>
		</template>
	</template>
</template>
