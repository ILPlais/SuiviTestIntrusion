<!--
	Rechiffrements à traiter et documents à détenteur unique d'un test
	(ged-chiffree-9, 11.11, 13.05).

	- « Rechiffrements à traiter » : documents dont l'utilisateur détient la clé
	  et qui doivent changer de clé après un départ ou une révocation forte
	  (d'abord adressés au propriétaire, puis à tout détenteur après relance).
	  Le navigateur déchiffre et rechiffre chaque document ; un échec laisse la
	  demande en attente, à relancer d'un clic.
	- Avancement (chef de projet, administrateur) : documents faits sur le total
	  de chaque demande, et relances quand elle est en retard.
	- « Documents à détenteur unique » (chef de projet, administrateur) :
	  documents qu'un départ rendrait illisibles, avec purge sur confirmation.
-->
<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import {
	fetchReencryptions,
	fetchSoleHolderDocuments,
	purgeDocument,
	reencryptItem,
	type ReencryptionItem,
	type ReencryptionProgress,
	type SoleHolderDocument,
} from '../api/departures'
import ActionIcon from './ActionIcon.vue'
import NfIcon from './NfIcon.vue'

const props = defineProps<{
	/** Identifiant (ULID) du test. */
	testId: string
	/** Vrai si l'utilisateur dirige le test (chef de projet, administrateur). */
	canManage: boolean
}>()

const emit = defineEmits<{
	/** Un document a été rechiffré ou purgé : la liste des documents est à relire. */
	changed: []
}>()

const { t } = useI18n()

const items = ref<ReencryptionItem[]>([])
const progress = ref<ReencryptionProgress[]>([])
const soleHolders = ref<SoleHolderDocument[]>([])
/** Élément ou document en cours de traitement, ou null. */
const busy = ref<string | null>(null)
const message = ref<string | null>(null)
const error = ref<string | null>(null)

/**
 * Charge les éléments à traiter et, pour la direction du test, l'avancement
 * et les documents à détenteur unique.
 *
 * @param testId Identifiant du test.
 */
async function load(testId: string): Promise<void> {
	try {
		const [reencryptions, sole] = await Promise.all([
			fetchReencryptions(testId),
			props.canManage ? fetchSoleHolderDocuments(testId) : Promise.resolve([]),
		])
		// Réponse d'un test quitté entre-temps : ignorée.
		if (testId === props.testId) {
			items.value = reencryptions.items
			progress.value = reencryptions.progress ?? []
			soleHolders.value = sole
		}
	} catch {
		error.value = t('auth.unexpected')
	}
}

/**
 * Libellé de la raison d'une demande.
 *
 * @param entry Élément ou demande.
 * @param entry.reason Raison de la demande.
 * @param entry.departed Compte concerné, ou null.
 * @returns La raison traduite, avec le compte concerné s'il est connu.
 */
function reasonOf(entry: { reason: string, departed: string | null }): string {
	const reason = t(`documents.reencryptions.reasons.${entry.reason}`)

	return entry.departed ? `${reason} (${t('documents.reencryptions.departed', { name: entry.departed })})` : reason
}

/**
 * Rechiffre un document dans le navigateur ; un échec laisse l'élément en
 * attente, à relancer.
 *
 * @param item Élément à traiter.
 */
async function reencrypt(item: ReencryptionItem): Promise<void> {
	if (busy.value !== null) {
		return
	}
	busy.value = item.id
	message.value = null
	error.value = null
	try {
		await reencryptItem(item)
		message.value = t('documents.reencryptions.done', { name: item.document.name })
		emit('changed')
	} catch (caught) {
		error.value = caught instanceof ApiError && caught.status === 422
			? caught.firstMessage()
			: t('documents.reencryptions.failed', { name: item.document.name })
	} finally {
		busy.value = null
		await load(props.testId)
	}
}

/**
 * Purge un document à détenteur unique, après confirmation.
 *
 * @param document Document à purger.
 */
async function purge(document: SoleHolderDocument): Promise<void> {
	if (busy.value !== null || !globalThis.confirm(t('documents.purge.confirm', { name: document.name }))) {
		return
	}
	busy.value = document.id
	message.value = null
	error.value = null
	try {
		await purgeDocument(document.id)
		message.value = t('documents.purge.done', { name: document.name })
		emit('changed')
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = null
		await load(props.testId)
	}
}

watch(() => props.testId, (testId) => {
	items.value = []
	progress.value = []
	soleHolders.value = []
	void load(testId)
}, { immediate: true })

defineExpose({ reload: () => load(props.testId) })
</script>

<template>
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
	<section
		v-if="items.length > 0"
		class="panel"
		aria-labelledby="rechiffrements-titre"
	>
		<h3
			id="rechiffrements-titre"
			class="panel-title"
		>
			<NfIcon name="key" />{{ t('documents.reencryptions.heading') }}
		</h3>
		<p>{{ t('documents.reencryptions.intro') }}</p>
		<ul class="reencryption-list">
			<li
				v-for="item in items"
				:key="item.id"
			>
				<p>
					<strong>{{ item.document.name }}</strong> — {{ reasonOf(item) }}
					<small v-if="item.reminders > 0">({{ t('documents.reencryptions.reminded', item.reminders) }})</small>
				</p>
				<button
					type="button"
					:disabled="busy !== null"
					:aria-label="t('documents.reencryptions.reencryptFor', { name: item.document.name })"
					@click="reencrypt(item)"
				>
					<ActionIcon
						name="key"
						:busy="busy === item.id"
					/>{{ t('documents.reencryptions.reencrypt') }}
				</button>
			</li>
		</ul>
	</section>
	<section
		v-if="progress.length > 0"
		class="panel"
		aria-labelledby="rechiffrements-avancement-titre"
	>
		<h3
			id="rechiffrements-avancement-titre"
			class="panel-title"
		>
			{{ t('documents.reencryptions.progressHeading') }}
		</h3>
		<ul>
			<li
				v-for="pending in progress"
				:key="pending.id"
			>
				<progress
					:value="pending.done"
					:max="pending.total"
					:aria-label="reasonOf(pending)"
				/>
				{{ t('documents.reencryptions.progress', { reason: reasonOf(pending), done: pending.done, total: pending.total }) }}
				<strong v-if="pending.reminders > 0">— {{ t('documents.reencryptions.late', pending.reminders) }}</strong>
			</li>
		</ul>
	</section>
	<section
		v-if="soleHolders.length > 0"
		class="panel"
		aria-labelledby="detenteur-unique-titre"
	>
		<h3
			id="detenteur-unique-titre"
			class="panel-title"
		>
			{{ t('documents.soleHolders.heading') }}
		</h3>
		<p>{{ t('documents.soleHolders.intro') }}</p>
		<ul class="reencryption-list">
			<li
				v-for="document in soleHolders"
				:key="document.id"
			>
				{{ t('documents.soleHolders.item', { name: document.name, holder: document.holder ?? '' }) }}
				<button
					type="button"
					class="danger"
					:disabled="busy !== null"
					:aria-label="t('documents.soleHolders.purgeFor', { name: document.name })"
					@click="purge(document)"
				>
					<ActionIcon
						name="delete"
						:busy="busy === document.id"
					/>{{ t('documents.soleHolders.purge') }}
				</button>
			</li>
		</ul>
	</section>
</template>

<style scoped>
/* Un document par ligne, son bouton à la suite ; le tiret de WebTUI resterait seul sur sa ligne. */
.reencryption-list {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
	padding: 0;
}

.reencryption-list li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 0.3lh 2ch;
}

.reencryption-list li::before {
	content: none;
}
</style>
