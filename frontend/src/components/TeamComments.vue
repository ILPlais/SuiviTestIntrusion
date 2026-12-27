<!--
	Fil de commentaires d'équipe (deroulement-4, 11.08 « Collaboration ») sur
	un test, une tâche, une vulnérabilité ou une mesure.

	- Réservé à l'équipe : pour le client final, l'API répond 403 et le fil ne
	  s'affiche pas.
	- Mentions : le choix d'un membre dans la liste ajoute « @Nom » au texte ;
	  seuls les membres encore cités à l'envoi sont mentionnés.
	- Le texte est affiché comme du texte (interpolation de Vue), mentions mises
	  en valeur, jamais comme du HTML (13.04). Il ne doit contenir aucun secret.
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../api/client'
import { deleteComment, fetchThread, postComment, threadPath, type CommentMember, type CommentSubject, type TeamComment } from '../api/comments'
import { formatDateTime } from '../utils/dates'
import { vFocusFirst } from '../utils/focusFirst'
import { mentionedIds, mentionSegments } from '../utils/mentions'
import ActionIcon from './ActionIcon.vue'
import LoadingThrobber from './LoadingThrobber.vue'

const props = defineProps<{
	/** Sujet du fil. */
	subject: CommentSubject
	/** Préfixe des identifiants HTML, unique dans la page. */
	idPrefix: string
	/** Niveau du titre du fil, selon la page (4 par défaut). */
	level?: 3 | 4
}>()

const { t, locale } = useI18n()

const comments = ref<TeamComment[]>([])
const mentionable = ref<CommentMember[]>([])
/** Membres choisis dans la liste pendant la saisie. */
const chosen = ref<CommentMember[]>([])
/** Vrai pendant la saisie d'un commentaire, ouverte à la demande. */
const writing = ref(false)
const body = ref('')
const pick = ref('')
const loading = ref(true)
const busy = ref(false)
/** Vrai si l'utilisateur n'a pas accès au fil (client final). */
const hidden = ref(false)
const error = ref<string | null>(null)

/** Chemin du fil, qui sert de clé de rechargement. */
const path = computed(() => threadPath(props.subject))

/**
 * Charge le fil du sujet courant.
 */
async function load(): Promise<void> {
	const requested = path.value
	loading.value = true
	error.value = null
	try {
		const thread = await fetchThread(props.subject)
		// Réponse (ou erreur) d'un sujet quitté entre-temps : ignorée.
		if (requested === path.value) {
			comments.value = thread.comments
			mentionable.value = thread.mentionable
			hidden.value = false
		}
	} catch (caught) {
		if (requested !== path.value) {
			return
		}
		if (caught instanceof ApiError && caught.status === 403) {
			hidden.value = true
		} else {
			error.value = t('auth.unexpected')
		}
	} finally {
		if (requested === path.value) {
			loading.value = false
		}
	}
}

/**
 * Ajoute la mention du membre choisi au texte.
 */
function mention(): void {
	const member = mentionable.value.find((candidate) => String(candidate.id) === pick.value)
	pick.value = ''
	if (member === undefined) {
		return
	}
	const separator = body.value === '' || body.value.endsWith(' ') || body.value.endsWith('\n') ? '' : ' '
	body.value = `${body.value}${separator}@${member.name} `
	if (!chosen.value.some((other) => other.id === member.id)) {
		chosen.value.push(member)
	}
}

/** Referme la saisie et l'oublie. */
function discard(): void {
	writing.value = false
	body.value = ''
	chosen.value = []
}

/** Abandonne la saisie, avec l'erreur qu'elle a pu provoquer. */
function cancel(): void {
	discard()
	error.value = null
}

/**
 * Envoie le commentaire saisi.
 */
async function send(): Promise<void> {
	const text = body.value.trim()
	if (text === '') {
		return
	}
	const requested = path.value
	busy.value = true
	error.value = null
	try {
		const created = await postComment(props.subject, text, mentionedIds(text, chosen.value))
		// Sujet quitté pendant l'envoi : le commentaire est enregistré, mais pas dans le fil affiché.
		if (requested === path.value) {
			comments.value.push(created)
			discard()
		}
	} catch (caught) {
		if (requested === path.value) {
			error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
		}
	} finally {
		busy.value = false
	}
}

/**
 * Retire un commentaire après confirmation.
 *
 * @param comment Commentaire à retirer.
 */
async function remove(comment: TeamComment): Promise<void> {
	if (!globalThis.confirm(t('comments.confirmDelete'))) {
		return
	}
	busy.value = true
	error.value = null
	try {
		await deleteComment(comment.id)
		comments.value = comments.value.filter((other) => other.id !== comment.id)
	} catch (caught) {
		error.value = caught instanceof ApiError ? caught.firstMessage() : t('auth.unexpected')
	} finally {
		busy.value = false
	}
}

watch(path, () => {
	discard()
	void load()
}, { immediate: true })
</script>

<template>
	<section
		v-if="!hidden"
		class="panel"
		:aria-labelledby="`${idPrefix}-titre`"
	>
		<component
			:is="`h${level ?? 4}`"
			:id="`${idPrefix}-titre`"
			class="panel-title"
		>
			{{ comments.length > 0 ? t('comments.titleCount', { count: comments.length }) : t('comments.title') }}
		</component>
		<LoadingThrobber
			v-if="loading"
			:label="t('common.loading')"
		/>
		<template v-else>
			<p v-if="comments.length === 0">
				{{ t('comments.none') }}
			</p>
			<ul
				v-else
				class="comment-list"
			>
				<li
					v-for="comment in comments"
					:key="comment.id"
				>
					<strong>{{ comment.author ?? t('comments.unknownAuthor') }}</strong>
					<small> · {{ formatDateTime(comment.created_at, locale) }}</small>
					<button
						v-if="comment.can_delete"
						type="button"
						class="link-button"
						:disabled="busy"
						:aria-label="t('comments.deleteOf', { author: comment.author ?? t('comments.unknownAuthor'), date: formatDateTime(comment.created_at, locale) })"
						@click="remove(comment)"
					>
						{{ t('comments.delete') }}
					</button>
					<p class="comment-body">
						<template
							v-for="(segment, index) in mentionSegments(comment.body, comment.mentions.map((member) => member.name))"
							:key="index"
						>
							<strong
								v-if="segment.mention"
								class="mention"
							>{{ segment.text }}</strong>
							<template v-else>
								{{ segment.text }}
							</template>
						</template>
					</p>
				</li>
			</ul>
		</template>
		<p
			v-if="error"
			role="alert"
		>
			{{ error }}
		</p>
		<button
			v-if="!writing && !loading"
			type="button"
			class="quiet"
			@click="writing = true"
		>
			<ActionIcon name="create" />{{ t('comments.new') }}
		</button>
		<form
			v-if="writing"
			v-focus-first
			@submit.prevent="send"
		>
			<label :for="`${idPrefix}-texte`">{{ t('comments.new') }}</label>
			<textarea
				:id="`${idPrefix}-texte`"
				v-model="body"
				maxlength="4000"
				rows="2"
				:aria-describedby="`${idPrefix}-aide`"
			/>
			<small :id="`${idPrefix}-aide`">{{ t('comments.help') }}</small>
			<div class="form-actions">
				<button
					type="submit"
					:disabled="busy || body.trim() === ''"
				>
					<ActionIcon
						name="create"
						:busy="busy"
					/>{{ t('comments.send') }}
				</button>
				<button
					type="button"
					class="quiet"
					@click="cancel"
				>
					<ActionIcon name="cancel" />{{ t('common.cancel') }}
				</button>
				<label
					:for="`${idPrefix}-mention`"
					class="visually-hidden"
				>{{ t('comments.mention') }}</label>
				<select
					:id="`${idPrefix}-mention`"
					v-model="pick"
					class="comment-mention"
					:disabled="mentionable.length === 0"
					@change="mention"
				>
					<option value="">
						{{ t('comments.chooseMember') }}
					</option>
					<option
						v-for="member in mentionable"
						:key="member.id"
						:value="String(member.id)"
					>
						{{ member.name }}
					</option>
				</select>
			</div>
		</form>
	</section>
</template>

<style scoped>
.comment-list {
	display: flex;
	flex-direction: column;
	gap: 0.5lh;
}

/* Le tiret de liste de WebTUI ferait double emploi avec le nom en gras. */
.comment-list li::before {
	content: none;
}

.comment-list .link-button {
	margin-inline-start: 2ch;
	font-size: 0.9em;
}

.comment-body {
	padding-inline-start: 1.5ch;
	border-inline-start: 2px solid var(--surface1);
	white-space: pre-wrap;
}

.comment-mention {
	width: 34ch;
}

.mention {
	color: var(--mauve);
}
</style>
