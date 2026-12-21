<!--
	Tâches à réattribuer d'un test (deroulement-2, 11.06) : tâches ouvertes dont
	plus aucun assigné n'est disponible, après la désactivation d'un compte ou le
	départ d'un membre de l'équipe. Signalées au chef de projet en tête du
	déroulement, avec un lien vers la fiche où il les réattribue. Rien ne
	s'affiche quand il n'y en a pas.
-->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fetchUnattendedTasks, type Task } from '../api/tasks'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
}>()

const { t } = useI18n()
const tasks = ref<Task[]>([])
const failed = ref(false)

/**
 * Charge les tâches à réattribuer.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	failed.value = false
	try {
		const received = await fetchUnattendedTasks(testId)
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			tasks.value = received
		}
	} catch {
		failed.value = testId === props.testId
	}
}

watch(() => props.testId, (testId) => {
	tasks.value = []
	void load(testId)
}, { immediate: true })
</script>

<template>
	<p
		v-if="failed"
		role="alert"
	>
		{{ t('tasks.unattended.failed') }}
	</p>
	<section
		v-if="tasks.length > 0"
		class="warn"
		aria-labelledby="taches-a-reattribuer"
	>
		<h3 id="taches-a-reattribuer">
			{{ t('tasks.unattended.heading') }}
		</h3>
		<p>{{ t('tasks.unattended.intro') }}</p>
		<ul>
			<li
				v-for="task in tasks"
				:key="task.id"
			>
				<RouterLink :to="{ name: 'task', params: { id: testId, taskId: task.id } }">
					{{ task.reference }} {{ task.title }}
				</RouterLink>
				({{ task.assignees.map((assignee) => assignee.name).join(', ') }})
			</li>
		</ul>
	</section>
</template>
