/**
 * Commentaires d'équipe et mentions (deroulement-4, 11.08 « Collaboration »).
 *
 * Un fil par sujet : le test, une tâche, une vulnérabilité ou sa mesure. Les
 * fils sont réservés à l'équipe (testeurs, chef de projet, administrateur) :
 * l'API répond 403 au client final. Le texte est en clair et ne doit contenir
 * aucun secret ; il s'affiche comme du texte, jamais comme du HTML.
 */

import { deleteJson, getJson, postJson } from './client'

/** Membre de l'équipe du test, mentionnable. */
export interface CommentMember {
	id: number
	name: string
}

/** Commentaire d'un fil. */
export interface TeamComment {
	id: string
	body: string
	author: string | null
	mentions: CommentMember[]
	created_at: string
	can_delete: boolean
}

/** Fil de commentaires, avec les membres que l'on peut mentionner. */
export interface CommentThread {
	comments: TeamComment[]
	mentionable: CommentMember[]
}

/** Sujet d'un fil de commentaires. */
export type CommentSubject =
	| { kind: 'test', id: string }
	| { kind: 'task', id: string }
	| { kind: 'vulnerability', id: string }
	| { kind: 'remediation', vulnerabilityId: string }

/**
 * Chemin de l'API du fil d'un sujet.
 *
 * @param subject Sujet du fil.
 * @returns Chemin relatif à `/api/v1`.
 */
export function threadPath(subject: CommentSubject): string {
	switch (subject.kind) {
		case 'test':
			return `/tests/${encodeURIComponent(subject.id)}/comments`
		case 'task':
			return `/tasks/${encodeURIComponent(subject.id)}/comments`
		case 'vulnerability':
			return `/vulnerabilities/${encodeURIComponent(subject.id)}/comments`
		case 'remediation':
			return `/vulnerabilities/${encodeURIComponent(subject.vulnerabilityId)}/remediation/comments`
	}
}

/**
 * Charge le fil d'un sujet.
 *
 * @param subject Sujet du fil.
 * @returns Les commentaires, du plus ancien au plus récent, et les membres mentionnables.
 */
export async function fetchThread(subject: CommentSubject): Promise<CommentThread> {
	const response = await getJson<{ data: TeamComment[], meta: { mentionable: CommentMember[] } }>(threadPath(subject))

	return { comments: response.data, mentionable: response.meta.mentionable }
}

/**
 * Ajoute un commentaire au fil d'un sujet.
 *
 * @param subject Sujet du fil.
 * @param body Texte du commentaire (en clair : aucun secret).
 * @param mentions Identifiants des membres mentionnés.
 * @returns Le commentaire enregistré.
 */
export async function postComment(subject: CommentSubject, body: string, mentions: number[]): Promise<TeamComment> {
	return (await postJson<{ data: TeamComment }>(threadPath(subject), { body, mentions })).data
}

/**
 * Retire un commentaire (son auteur, ou le chef de projet).
 *
 * @param commentId Identifiant du commentaire.
 */
export async function deleteComment(commentId: string): Promise<void> {
	await deleteJson(`/team-comments/${encodeURIComponent(commentId)}`)
}
