<!--
	Déroulement d'un test (maquette 05 de 15.01, 11.08) : onglet des objectifs
	(engagement-6) puis un onglet par phase active, avec ses tâches achevées sur
	ses tâches (deroulement-1). Un onglet est monté à sa première ouverture, puis
	gardé.

	Le chef de projet découpe le test : il désactive les phases dont le test n'a
	pas besoin et en ajoute (cadre « Phases du test », ouvert à la demande par
	« Gérer les phases ») ; une phase qui contient des tâches ou des
	vulnérabilités reste active (refus de l'API, affiché). L'équipe du test
	déclare les tâches. Les tâches dont plus aucun assigné n'est disponible lui
	sont signalées en tête (deroulement-2).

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
import UnattendedTasks from '../components/UnattendedTasks.vue'
import { vFocusFirst } from '../utils/focusFirst'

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

/** Vrai pendant le réglage des phases, ouvert à la demande par le chef de projet. */
const managingPhases = ref(false)
/** Phases cochées comme actives dans le formulaire du chef de projet. */
const activeChoice = ref<string[]>([])
const newPhase = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const message = ref<string | null>(null)

const activePhases = computed(() => phases.value.filter((phase) => phase.active))
const canManagePhases = computed(() => phases.value.some((phase) => phase.can_manage))
/** Phases dont la case diffère de l'état enregistré. */
const changedPhases = computed(() => phases.value.filter((phase) => phase.active !== activeChoice.value.includes(phase.id)))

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
 * Charge les phases du test et leurs compteurs. Les cases changées et pas
 * encore enregistrées gardent le choix de l'utilisateur, sauf demande contraire.
 *
 * @param testId Identifiant du test.
 * @param keepChoices Faux pour revenir à l'état du serveur (après l'enregistrement des phases).
 */
async function loadPhases(testId: string, keepChoices = true): Promise<void> {
	try {
		const received = await fetchPhases(testId)
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.id) {
			const known = new Map(phases.value.map((phase) => [phase.id, phase.active]))
			const chosen = new Set(activeChoice.value)
			phases.value = received
			activeChoice.value = received
				.filter((phase) => keepChoices && known.has(phase.id) && known.get(phase.id) !== chosen.has(phase.id) ? chosen.has(phase.id) : phase.active)
				.map((phase) => phase.id)
		}
	} catch {
		error.value = t('auth.unexpected')
	}
}

/**
 * Message affichable d'une erreur d'appel à l'API.
 *
 * @param caught Erreur attrapée.
 * @returns Le message.
 */
function reasonOf(caught: unknown): string {
	return caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
}

/**
 * Relit les phases et le test après une écriture, puis rend la main : les
 * boutons restent inactifs jusque-là, pour qu'un second clic ne rejoue pas
 * l'écriture.
 *
 * @param keepChoices Faux pour ramener les cases à l'état du serveur.
 */
async function reload(keepChoices: boolean): Promise<void> {
	await loadPhases(props.id, keepChoices)
	await context?.refresh()
	busy.value = false
}

/** Referme le réglage des phases : la saisie revient à l'état enregistré. */
function closePhases(): void {
	managingPhases.value = false
	activeChoice.value = activePhases.value.map((phase) => phase.id)
	newPhase.value = ''
	error.value = null
}

/** Ouvre le réglage des phases, ou l'abandonne s'il est ouvert. */
function togglePhases(): void {
	if (managingPhases.value) {
		closePhases()
	} else {
		managingPhases.value = true
	}
}

/**
 * Enregistre l'activation des phases modifiées, puis referme le réglage. Un
 * refus (phase qui contient des tâches ou des vulnérabilités) n'arrête pas les
 * suivantes : les phases refusées sont nommées, leur case revient à l'état
 * enregistré et le réglage reste ouvert.
 */
async function savePhases(): Promise<void> {
	const changed = changedPhases.value
	const refused: string[] = []
	let reason = ''
	busy.value = true
	error.value = null
	message.value = null
	for (const phase of changed) {
		try {
			await updatePhase(phase.id, { active: !phase.active })
		} catch (caught) {
			refused.push(phaseLabel(phase, t))
			reason = reasonOf(caught)
		}
	}
	if (refused.length > 0) {
		error.value = t('progress.phases.refused', { names: refused.join(', '), reason })
	}
	if (refused.length < changed.length || changed.length === 0) {
		message.value = t('progress.phases.saved')
	}
	await reload(false)
	// Un nom de phase saisi mais pas encore ajouté serait perdu à la fermeture.
	if (error.value === null && newPhase.value.trim() === '') {
		closePhases()
	}
}

/**
 * Ajoute une phase au test, après les autres, puis referme le réglage ; il
 * reste ouvert tant que des cases changées ne sont pas enregistrées.
 */
async function addPhase(): Promise<void> {
	busy.value = true
	error.value = null
	message.value = null
	try {
		await createPhase(props.id, newPhase.value.trim())
		newPhase.value = ''
		message.value = t('progress.phases.added')
	} catch (caught) {
		error.value = reasonOf(caught)
	}
	await reload(true)
	if (error.value === null && changedPhases.value.length === 0) {
		closePhases()
	}
}

watch(() => props.id, (id) => {
	phases.value = []
	managingPhases.value = false
	activeChoice.value = []
	newPhase.value = ''
	busy.value = false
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
		<UnattendedTasks
			v-if="test.can_manage"
			:test-id="id"
		/>
		<div class="tabs-bar">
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
			<button
				v-if="canManagePhases"
				type="button"
				class="quiet"
				:aria-expanded="managingPhases"
				@click="togglePhases"
			>
				<ActionIcon name="phases" />{{ t('progress.phases.open') }}
			</button>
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
		<fieldset
			v-if="canManagePhases && managingPhases"
			v-focus-first
			class="panel"
		>
			<legend>{{ t('progress.phases.legend') }}</legend>
			<form @submit.prevent="savePhases">
				<div class="checks">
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
				</div>
				<div class="form-actions">
					<button
						type="submit"
						:disabled="busy"
					>
						<ActionIcon
							name="save"
							:busy="busy"
						/>{{ t('progress.phases.save') }}
					</button>
					<button
						type="button"
						class="quiet"
						@click="closePhases"
					>
						<ActionIcon name="cancel" />{{ t('common.cancel') }}
					</button>
				</div>
			</form>
			<form
				class="toolbar"
				@submit.prevent="addPhase"
			>
				<label>
					{{ t('progress.phases.newName') }}
					<input
						v-model="newPhase"
						required
						maxlength="100"
					>
				</label>
				<button
					type="submit"
					class="quiet"
					:disabled="busy"
				>
					<ActionIcon name="create" />{{ t('progress.phases.add') }}
				</button>
			</form>
		</fieldset>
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
