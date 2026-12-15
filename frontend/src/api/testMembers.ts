/**
 * Équipe d'un test (engagement-9, 13.05) : types renvoyés par l'API et appels.
 * L'équipe forme les détenteurs des CEK des contenus chiffrés du test ; ses clés
 * publiques et empreintes servent au chiffrement des preuves (ged-chiffree-3).
 */
import { deleteJson, getJson, postJson } from './client'

/** Rôle d'un membre dans le test : jamais le client final. */
export type TestMemberRole = 'project_manager' | 'tester'

/** Membre de l'équipe (GET /api/v1/tests/{id}/members). */
export interface TestMember {
	user_id: number
	name: string
	role: TestMemberRole
	/** Clé publique OpenPGP armurée, ou null si le compte n'a pas encore de coffre. */
	public_key: string | null
	/** Empreinte v6 de la clé, à vérifier hors bande ; null sans coffre. */
	key_fingerprint: string | null
}

/** Compte affectable (GET /api/v1/tests/{id}/members/candidates). */
export interface TestMemberCandidate {
	user_id: number
	name: string
	role: TestMemberRole
	key_fingerprint: string | null
}

/**
 * Chemin de l'équipe d'un test.
 *
 * @param testId Identifiant (ULID) du test.
 * @returns Le chemin relatif à /api/v1.
 */
function path(testId: string): string {
	return `/tests/${encodeURIComponent(testId)}/members`
}

/**
 * Équipe du test.
 *
 * @param testId Identifiant du test.
 * @returns Les membres, dans l'ordre d'affectation.
 */
export async function fetchMembers(testId: string): Promise<TestMember[]> {
	return (await getJson<{ data: TestMember[] }>(path(testId))).data
}

/**
 * Comptes affectables, pour le chef de projet.
 *
 * @param testId Identifiant du test.
 * @returns Les candidats, triés par nom.
 */
export async function fetchCandidates(testId: string): Promise<TestMemberCandidate[]> {
	return (await getJson<{ data: TestMemberCandidate[] }>(`${path(testId)}/candidates`)).data
}

/**
 * Affecte un compte à l'équipe.
 *
 * @param testId Identifiant du test.
 * @param userId Compte à affecter.
 * @returns Le nouveau membre.
 */
export async function addMember(testId: string, userId: number): Promise<TestMember> {
	return (await postJson<{ data: TestMember }>(path(testId), { user_id: userId })).data
}

/**
 * Retire un membre de l'équipe ; ses accès aux contenus du test sont retirés
 * et leur rechiffrement demandé si le test est ouvert (ged-chiffree-9).
 *
 * @param testId Identifiant du test.
 * @param userId Compte à retirer.
 * @param confirmLastHolder Confirmation explicite s'il est le dernier détenteur de documents.
 */
export async function removeMember(testId: string, userId: number, confirmLastHolder = false): Promise<void> {
	await deleteJson(`${path(testId)}/${userId}`, { confirm_last_holder: confirmLastHolder })
}

/**
 * Empreinte découpée en groupes de quatre caractères, pour la lecture et la
 * comparaison hors bande.
 *
 * @param fingerprint Empreinte hexadécimale.
 * @returns L'empreinte groupée.
 */
export function groupFingerprint(fingerprint: string): string {
	return fingerprint.toUpperCase().match(/.{1,4}/g)?.join(' ') ?? ''
}
