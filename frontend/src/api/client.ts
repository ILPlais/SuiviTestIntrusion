/**
 * Client de l'API REST versionnée (11.03).
 *
 * La SPA et l'API partagent la même origine : les requêtes emportent les
 * cookies de session Sanctum, sans CORS (13.06). Les requêtes qui modifient
 * quelque chose portent le jeton CSRF de Sanctum (en-tête X-XSRF-TOKEN, lu dans
 * le cookie XSRF-TOKEN, obtenu au besoin par /sanctum/csrf-cookie). Chaque
 * requête est comptée pendant son exécution (activity.ts) : l'en-tête affiche
 * un throbber tant qu'il en reste une (socle-8).
 */

import { track } from './activity'

/** Préfixe de toutes les routes de l'API. */
export const API_BASE = '/api/v1'

/** Erreur de l'API, au format {code, message, details} (11.03). */
export class ApiError extends Error {
	readonly status: number
	readonly code: string
	readonly details: Record<string, string[]>

	/**
	 * Construit l'erreur à partir de la réponse de l'API.
	 *
	 * @param status Statut HTTP.
	 * @param code Code d'erreur stable (ex. `validation_failed`).
	 * @param message Message traduit, affichable.
	 * @param details Messages par champ, pour une erreur de validation.
	 */
	constructor(status: number, code: string, message: string, details: Record<string, string[]> = {}) {
		super(message)
		this.status = status
		this.code = code
		this.details = details
	}

	/**
	 * Premier message d'erreur d'un champ, ou le message général.
	 *
	 * @returns Le premier message de champ, sinon le message général.
	 */
	firstMessage(): string {
		const first = Object.values(this.details)[0]?.[0]

		return first ?? this.message
	}
}

/**
 * Envoie une requête GET à l'API et demande une réponse JSON.
 *
 * @param path Chemin relatif à `/api/v1`, commençant par `/` (ex. `/health`).
 * @returns La réponse HTTP brute ; l'appelant interprète le code et le corps.
 */
export function apiGet(path: string): Promise<Response> {
	return track(fetch(`${API_BASE}${path}`, {
		method: 'GET',
		credentials: 'same-origin',
		// La page est servie en « Referrer-Policy: no-referrer » (13.06) et un GET de même
		// origine n'envoie pas d'en-tête Origin : sans Referer, Sanctum ne reconnaît pas la
		// SPA et ignore la session (401). « same-origin » ne l'envoie qu'à l'application.
		referrerPolicy: 'same-origin',
		headers: { Accept: 'application/json' },
	}))
}

/**
 * GET qui renvoie le corps JSON, ou lève une ApiError.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @returns Le corps JSON décodé.
 */
export async function getJson<T>(path: string): Promise<T> {
	return parse<T>(await apiGet(path))
}

/**
 * POST (JSON) avec jeton CSRF ; renvoie le corps JSON (null pour 204), ou lève une ApiError.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @param body Corps envoyé en JSON.
 * @returns Le corps JSON décodé, ou null pour 204.
 */
export async function postJson<T = null>(path: string, body: unknown = {}): Promise<T> {
	return send<T>('POST', path, body)
}

/**
 * POST multipart avec jeton CSRF (partie d'un blob de la GED, ged-chiffree-3) ;
 * le navigateur pose lui-même l'en-tête Content-Type et sa frontière.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @param form Champs et fichiers envoyés.
 * @returns Le corps JSON décodé, ou null pour 204.
 */
export async function postForm<T = null>(path: string, form: FormData): Promise<T> {
	const response = await track(fetch(`${API_BASE}${path}`, {
		method: 'POST',
		credentials: 'same-origin',
		referrerPolicy: 'same-origin',
		headers: {
			'Accept': 'application/json',
			'X-XSRF-TOKEN': await csrfToken(),
		},
		body: form,
	}))

	return parse<T>(response)
}

/**
 * DELETE (JSON) avec jeton CSRF ; renvoie le corps JSON (null pour 204), ou lève une ApiError.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @param body Corps envoyé en JSON.
 * @returns Le corps JSON décodé, ou null pour 204.
 */
export async function deleteJson<T = null>(path: string, body: unknown = {}): Promise<T> {
	return send<T>('DELETE', path, body)
}

/**
 * PATCH (JSON) avec jeton CSRF : modifie les champs fournis.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @param body Champs modifiés, envoyés en JSON.
 * @returns Le corps JSON décodé.
 */
export async function patchJson<T>(path: string, body: unknown): Promise<T> {
	return send<T>('PATCH', path, body)
}

/**
 * PUT (JSON) avec jeton CSRF : remplace la ressource.
 *
 * @param path Chemin relatif à `/api/v1`.
 * @param body Ressource complète, envoyée en JSON.
 * @returns Le corps JSON décodé.
 */
export async function putJson<T>(path: string, body: unknown): Promise<T> {
	return send<T>('PUT', path, body)
}

/**
 * Requête qui modifie quelque chose : corps JSON et jeton CSRF de Sanctum.
 *
 * @param method Verbe HTTP.
 * @param path Chemin relatif à `/api/v1`.
 * @param body Corps envoyé en JSON.
 * @returns Le corps JSON décodé, ou null pour 204.
 */
async function send<T>(method: 'POST' | 'PUT' | 'PATCH' | 'DELETE', path: string, body: unknown): Promise<T> {
	const response = await track(fetch(`${API_BASE}${path}`, {
		method,
		credentials: 'same-origin',
		referrerPolicy: 'same-origin',
		headers: {
			'Accept': 'application/json',
			'Content-Type': 'application/json',
			'X-XSRF-TOKEN': await csrfToken(),
		},
		body: JSON.stringify(body),
	}))

	return parse<T>(response)
}

/**
 * Lit le corps d'une réponse : JSON en cas de succès, ApiError sinon.
 *
 * @param response Réponse HTTP reçue.
 * @returns Le corps JSON décodé, ou null pour 204.
 */
async function parse<T>(response: Response): Promise<T> {
	if (response.status === 204) {
		return null as T
	}

	const body = await response.json().catch(() => null)
	if (!response.ok) {
		throw new ApiError(response.status, body?.code ?? 'internal_error', body?.message ?? response.statusText, body?.details ?? {})
	}

	return body as T
}

/**
 * Jeton CSRF de Sanctum, lu dans le cookie XSRF-TOKEN (obtenu au besoin). Laravel
 * le renouvelle à la déconnexion ; il est relu à chaque requête.
 *
 * @returns La valeur du jeton, à placer dans l'en-tête X-XSRF-TOKEN.
 */
async function csrfToken(): Promise<string> {
	let token = readCookie('XSRF-TOKEN')
	if (token === null) {
		await track(fetch('/sanctum/csrf-cookie', { credentials: 'same-origin', referrerPolicy: 'same-origin' }))
		token = readCookie('XSRF-TOKEN')
	}

	return token ?? ''
}

/**
 * Valeur décodée d'un cookie lisible par la page, ou null.
 *
 * @param name Nom du cookie.
 * @returns La valeur décodée, ou null si le cookie est absent.
 */
function readCookie(name: string): string | null {
	const entry = document.cookie.split('; ').find((cookie) => cookie.startsWith(`${name}=`))

	return entry ? decodeURIComponent(entry.slice(name.length + 1)) : null
}
