<!--
	Méthodologies d'un test (engagement-6, 11.13) : méthodologies déclarées
	avec leur version, leur date de publication et leur état de maintenance,
	déclaration depuis le catalogue, correspondance des phases internes.

	- Aucune méthodologie n'est exigée ; une entrée du catalogue n'est
	  déclarée qu'une fois, « Autre » autant de fois que nécessaire.
	- Une méthodologie qui n'est plus maintenue, ou plus révisée, est signalée
	  dès sa sélection, puis tant qu'elle reste déclarée.
	- La correspondance proposée par le catalogue (PTES, NIST SP 800-115)
	  s'applique à la déclaration ; elle se modifie phase par phase.
	- La déclaration et la modification s'ouvrent à la demande au-dessus du
	  tableau, une seule à la fois.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	declareMethodology,
	fetchMethodologies,
	fetchMethodologyCatalog,
	needsMaintenanceWarning,
	removeMethodology,
	updateMethodology,
	type CatalogMethodology,
	type MethodologyChanges,
	type MethodologyCode,
	type MethodologyMaintenance,
	type TestMethodology,
} from '../api/methodologies'
import type { Phase } from '../api/penetrationTests'
import { phaseLabel } from '../api/tasks'
import { vFocusFirst } from '../utils/focusFirst'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Phases internes du test, dans l'ordre. */
	phases: readonly Phase[]
	/** Vrai si l'utilisateur peut modifier les méthodologies (équipe du test). */
	canManage: boolean
}>()

const { t } = useI18n()

/** Badge de chaque état de maintenance. */
const MAINTENANCE_TAGS: Record<MethodologyMaintenance, string> = {
	active: 'tag-green',
	not_revised: 'tag-yellow',
	unmaintained: 'tag-red',
}

const catalog = ref<CatalogMethodology[]>([])
const methodologies = ref<TestMethodology[]>([])
const loading = ref(true)
const busy = ref(false)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/** Vrai pendant la déclaration d'une méthodologie. */
const declaring = ref(false)
const chosen = ref<MethodologyCode | ''>('')
const declaration = ref({ name: '', version: '', published: '' })

/** Méthodologie dont la correspondance est en cours de modification. */
const editing = ref<TestMethodology | null>(null)
const editForm = ref({ name: '', version: '', published: '', mapping: {} as Record<string, string> })

/** Entrées du catalogue encore déclarables : « Autre » l'est toujours. */
const available = computed(() => catalog.value.filter((entry) => entry.code === 'other'
	|| !methodologies.value.some((methodology) => methodology.code === entry.code)))

/** Entrée du catalogue choisie dans le formulaire de déclaration. */
const chosenEntry = computed(() => catalog.value.find((entry) => entry.code === chosen.value) ?? null)

/** Méthodologies déclarées à signaler. */
const warnings = computed(() => methodologies.value.filter(needsMaintenanceWarning))

/** Phases triées par position. */
const orderedPhases = computed(() => [...props.phases].sort((a, b) => a.position - b.position))

/**
 * Texte saisi, ou null s'il est vide.
 *
 * @param value Saisie.
 * @returns La saisie sans espaces de bord, ou null.
 */
function optional(value: string): string | null {
	const trimmed = value.trim()

	return trimmed === '' ? null : trimmed
}

/**
 * Charge le catalogue et les méthodologies du test.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	loading.value = true
	error.value = null
	try {
		const [entries, declared] = await Promise.all([fetchMethodologyCatalog(), fetchMethodologies(testId)])
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			catalog.value = entries
			methodologies.value = declared
		}
	} catch {
		error.value = t('auth.unexpected')
	} finally {
		loading.value = false
	}
}

/**
 * Exécute une écriture, annonce son résultat puis recharge la liste.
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
		methodologies.value = await fetchMethodologies(props.testId)

		return true
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')

		return false
	} finally {
		busy.value = false
	}
}

/** Referme le formulaire ouvert, déclaration ou modification, et oublie la saisie. */
function close(): void {
	declaring.value = false
	chosen.value = ''
	declaration.value = { name: '', version: '', published: '' }
	editing.value = null
}

/** Abandonne la saisie, avec l'erreur qu'elle a pu provoquer. */
function cancel(): void {
	close()
	error.value = null
}

/** Ouvre la déclaration à la place d'une modification, ou l'abandonne si elle est ouverte. */
function toggleDeclaring(): void {
	const opening = !declaring.value
	cancel()
	declaring.value = opening
}

/** Déclare la méthodologie choisie, puis referme le formulaire. */
async function declare(): Promise<void> {
	if (chosen.value === '') {
		return
	}

	const code = chosen.value
	const body = code === 'other'
		? { code, name: declaration.value.name.trim(), version: optional(declaration.value.version), published: optional(declaration.value.published) }
		: { code }
	if (await write(() => declareMethodology(props.testId, body), t('methodologies.declared'))) {
		close()
	}
}

/**
 * Ouvre la modification d'une méthodologie (version, date, correspondance), à
 * la place d'une déclaration ouverte.
 *
 * @param methodology Méthodologie déclarée.
 */
function edit(methodology: TestMethodology): void {
	cancel()
	editing.value = methodology
	editForm.value = {
		name: methodology.name,
		version: methodology.version ?? '',
		published: methodology.published ?? '',
		mapping: Object.fromEntries(orderedPhases.value.map((phase) => [phase.id, methodology.phase_mapping[phase.id] ?? ''])),
	}
}

/** Enregistre la méthodologie en cours de modification. */
async function saveEdit(): Promise<void> {
	const methodology = editing.value
	if (!methodology) {
		return
	}

	const changes: MethodologyChanges = {
		version: optional(editForm.value.version),
		published: optional(editForm.value.published),
		// Les libellés vides sont retirés par le serveur.
		phase_mapping: editForm.value.mapping,
	}
	if (methodology.code === 'other') {
		changes.name = editForm.value.name.trim()
	}
	if (await write(() => updateMethodology(methodology.id, changes), t('common.saved'))) {
		close()
	}
}

/**
 * Retire une méthodologie du test, après confirmation.
 *
 * @param methodology Méthodologie déclarée.
 */
async function remove(methodology: TestMethodology): Promise<void> {
	if (!globalThis.confirm(t('methodologies.confirmRemove', { name: methodology.name }))) {
		return
	}

	if (await write(() => removeMethodology(methodology.id), t('methodologies.removed')) && editing.value?.id === methodology.id) {
		close()
	}
}

/**
 * Étapes de la méthodologie mises en regard d'une phase, pour le tableau.
 *
 * @param methodology Méthodologie déclarée.
 * @returns Une ligne par phase qui a une correspondance.
 */
function mappingLines(methodology: TestMethodology): { phase: Phase, step: string }[] {
	return orderedPhases.value
		.filter((phase) => methodology.phase_mapping[phase.id])
		.map((phase) => ({ phase, step: methodology.phase_mapping[phase.id] }))
}

watch(() => props.testId, (testId) => {
	message.value = null
	close()
	void load(testId)
}, { immediate: true })
</script>

<template>
	<section
		class="panel"
		aria-labelledby="methodologies-titre"
	>
		<h3
			id="methodologies-titre"
			class="panel-title"
		>
			{{ t('methodologies.heading') }}
		</h3>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<template v-else>
			<div class="toolbar">
				<p class="intro">
					{{ t('methodologies.intro') }}
				</p>
				<button
					v-if="canManage"
					type="button"
					:class="{ quiet: declaring || editing !== null }"
					:aria-expanded="declaring"
					:disabled="busy"
					@click="toggleDeclaring"
				>
					<ActionIcon name="create" />{{ t('methodologies.declare') }}
				</button>
			</div>
			<p
				v-for="methodology in warnings"
				:key="methodology.id"
				class="warn"
			>
				{{ t(`methodologies.warnings.${methodology.maintenance}`, { name: methodology.name }) }}
			</p>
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
			<form
				v-if="canManage && declaring"
				v-focus-first
				@submit.prevent="declare"
			>
				<fieldset class="panel soft">
					<legend>{{ t('methodologies.declare') }}</legend>
					<label for="methodologie-choix">{{ t('methodologies.choose') }}</label>
					<select
						id="methodologie-choix"
						v-model="chosen"
						required
					>
						<option value="">
							{{ t('methodologies.chooseNone') }}
						</option>
						<option
							v-for="entry in available"
							:key="entry.code"
							:value="entry.code"
						>
							{{ entry.code === 'other' ? t('methodologies.other') : entry.name }}
						</option>
					</select>
					<template v-if="chosenEntry && chosenEntry.code !== 'other'">
						<p>
							{{ t('methodologies.catalogEntry', {
								version: chosenEntry.version ?? t('common.none'),
								published: chosenEntry.published ?? t('common.none'),
							}) }}
							<span
								v-if="chosenEntry.maintenance"
								class="tag"
								:class="MAINTENANCE_TAGS[chosenEntry.maintenance]"
							>{{ t(`methodologies.maintenances.${chosenEntry.maintenance}`) }}</span>
						</p>
						<p
							v-if="needsMaintenanceWarning(chosenEntry)"
							class="warn"
							role="alert"
						>
							{{ t(`methodologies.warnings.${chosenEntry.maintenance}`, { name: chosenEntry.name }) }}
						</p>
					</template>
					<template v-if="chosen === 'other'">
						<label for="methodologie-autre-nom">{{ t('methodologies.otherName') }}</label>
						<input
							id="methodologie-autre-nom"
							v-model="declaration.name"
							required
							maxlength="255"
						>
						<label for="methodologie-autre-version">{{ t('methodologies.version') }}</label>
						<input
							id="methodologie-autre-version"
							v-model="declaration.version"
							maxlength="64"
						>
						<label for="methodologie-autre-publication">{{ t('methodologies.published') }}</label>
						<input
							id="methodologie-autre-publication"
							v-model="declaration.published"
							maxlength="64"
						>
					</template>
					<div class="form-actions">
						<button
							type="submit"
							:disabled="busy || chosen === ''"
						>
							<ActionIcon
								name="create"
								:busy="busy"
							/>{{ t('methodologies.declareButton') }}
						</button>
						<button
							type="button"
							class="quiet"
							@click="cancel"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</fieldset>
			</form>
			<form
				v-if="canManage && editing"
				:key="editing.id"
				v-focus-first
				@submit.prevent="saveEdit"
			>
				<fieldset class="panel soft">
					<legend>{{ t('methodologies.editing', { name: editing.name }) }}</legend>
					<template v-if="editing.code === 'other'">
						<label for="methodologie-nom">{{ t('methodologies.otherName') }}</label>
						<input
							id="methodologie-nom"
							v-model="editForm.name"
							required
							maxlength="255"
						>
					</template>
					<label for="methodologie-version">{{ t('methodologies.version') }}</label>
					<input
						id="methodologie-version"
						v-model="editForm.version"
						maxlength="64"
					>
					<label for="methodologie-publication">{{ t('methodologies.published') }}</label>
					<input
						id="methodologie-publication"
						v-model="editForm.published"
						maxlength="64"
					>
					<table>
						<caption>{{ t('methodologies.mappingCaption', { name: editing.name }) }}</caption>
						<thead>
							<tr>
								<th scope="col">
									{{ t('methodologies.internalPhase') }}
								</th>
								<th scope="col">
									{{ t('methodologies.step') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="phase in orderedPhases"
								:key="phase.id"
							>
								<th scope="row">
									<label :for="`correspondance-${phase.id}`">{{ phaseLabel(phase, t) }}</label>
								</th>
								<td>
									<input
										:id="`correspondance-${phase.id}`"
										v-model="editForm.mapping[phase.id]"
										maxlength="255"
									>
								</td>
							</tr>
						</tbody>
					</table>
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
							@click="cancel"
						>
							<ActionIcon name="cancel" />{{ t('common.cancel') }}
						</button>
					</div>
				</fieldset>
			</form>
			<p v-if="methodologies.length === 0">
				{{ t('methodologies.empty') }}
			</p>
			<table v-else>
				<caption class="visually-hidden">
					{{ t('methodologies.caption') }}
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{{ t('methodologies.name') }}
						</th>
						<th scope="col">
							{{ t('methodologies.version') }}
						</th>
						<th scope="col">
							{{ t('methodologies.published') }}
						</th>
						<th scope="col">
							{{ t('methodologies.maintenance') }}
						</th>
						<th scope="col">
							{{ t('methodologies.mapping') }}
						</th>
						<th
							v-if="canManage"
							scope="col"
						>
							<span class="visually-hidden">{{ t('methodologies.actions') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="methodology in methodologies"
						:key="methodology.id"
					>
						<th scope="row">
							<a
								v-if="methodology.url"
								:href="methodology.url"
								target="_blank"
								rel="noopener noreferrer"
							>{{ methodology.name }}</a>
							<template v-else>
								{{ methodology.name }}
							</template>
						</th>
						<td>{{ methodology.version ?? t('common.none') }}</td>
						<td>{{ methodology.published ?? t('common.none') }}</td>
						<td>
							<span
								v-if="methodology.maintenance"
								class="tag"
								:class="MAINTENANCE_TAGS[methodology.maintenance]"
							>{{ t(`methodologies.maintenances.${methodology.maintenance}`) }}</span>
							<template v-else>
								{{ t('methodologies.noMaintenance') }}
							</template>
						</td>
						<td>
							<ul v-if="mappingLines(methodology).length > 0">
								<li
									v-for="line in mappingLines(methodology)"
									:key="line.phase.id"
								>
									{{ t('methodologies.mappingLine', { phase: phaseLabel(line.phase, t), step: line.step }) }}
								</li>
							</ul>
							<template v-else>
								{{ t('methodologies.noMapping') }}
							</template>
						</td>
						<td
							v-if="canManage"
							class="row-actions"
						>
							<button
								type="button"
								:disabled="busy"
								:aria-label="t('methodologies.editNamed', { name: methodology.name })"
								@click="edit(methodology)"
							>
								<ActionIcon name="edit" />{{ t('common.edit') }}
							</button>
							<button
								type="button"
								:disabled="busy"
								:aria-label="t('methodologies.removeNamed', { name: methodology.name })"
								@click="remove(methodology)"
							>
								<ActionIcon name="delete" />{{ t('methodologies.remove') }}
							</button>
						</td>
					</tr>
				</tbody>
			</table>
		</template>
	</section>
</template>

<style scoped>
/* L'introduction occupe la place libre et passe à la ligne, le bouton reste à sa droite. */
.intro {
	flex: 1 1 40ch;
}

/* Formulaire ouvert dans le cadre : toute la largeur. */
form > .panel {
	align-self: stretch;
}
</style>
