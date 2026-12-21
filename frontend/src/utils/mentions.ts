/**
 * Mentions dans les commentaires d'équipe (deroulement-4).
 *
 * Une mention s'écrit « `@Nom du membre` » dans le texte ; la liste des membres
 * mentionnés est envoyée à part, par identifiant. Ces fonctions découpent le
 * texte pour mettre les mentions en valeur (sans HTML : chaque segment est
 * inséré comme du texte par Vue) et retrouvent les membres encore cités.
 */

/** Segment d'un commentaire : texte simple ou mention d'un membre. */
export interface CommentSegment {
	text: string
	mention: boolean
}

/**
 * Découpe un texte en segments, en isolant chaque « `@Nom` » des membres
 * donnés. Le nom le plus long l'emporte (« `@Anne Marie` » avant « `@Anne` »).
 *
 * @param body Texte du commentaire.
 * @param names Noms des membres mentionnés.
 * @returns Les segments, dans l'ordre du texte ; leur concaténation redonne le texte.
 */
export function mentionSegments(body: string, names: string[]): CommentSegment[] {
	const tokens = [...new Set(names.filter((name) => name !== ''))]
		.sort((left, right) => right.length - left.length)
		.map((name) => `@${name}`)
	const segments: CommentSegment[] = []
	let plain = ''
	let index = 0

	while (index < body.length) {
		const token = body[index] === '@' ? tokens.find((candidate) => body.startsWith(candidate, index)) : undefined
		if (token === undefined) {
			plain += body[index]
			index++
			continue
		}
		if (plain !== '') {
			segments.push({ text: plain, mention: false })
			plain = ''
		}
		segments.push({ text: token, mention: true })
		index += token.length
	}
	if (plain !== '') {
		segments.push({ text: plain, mention: false })
	}

	return segments
}

/**
 * Garde, parmi les membres choisis, ceux dont la mention figure encore dans
 * le texte : une mention effacée pendant la saisie n'est pas envoyée.
 *
 * @param body Texte du commentaire.
 * @param members Membres choisis dans la liste.
 * @returns Identifiants des membres encore mentionnés, sans doublon.
 */
export function mentionedIds(body: string, members: { id: number, name: string }[]): number[] {
	// Même découpage que l'affichage : « @Anne Marie » ne mentionne pas « Anne ».
	const cited = new Set(mentionSegments(body, members.map((member) => member.name))
		.filter((segment) => segment.mention)
		.map((segment) => segment.text.slice(1)))

	return [...new Set(members.filter((member) => cited.has(member.name)).map((member) => member.id))]
}
