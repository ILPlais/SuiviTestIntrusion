/**
 * Worker du prototype de chiffrement en flux (ged-chiffree-3, 13.01, 13.04).
 *
 * Il reproduit, hors de la SPA, le chemin qu'emprunteront les preuves :
 *
 * 1. clair lu en flux (ici généré, à la place de `File.stream()`) ;
 * 2. chiffrement SEIPD v2 (AES-256-GCM, blocs de 256 Kio) avec une CEK aléatoire,
 *    sans destinataire ; trousseau de PKESK v6 calculé à part pour l'équipe (13.05) ;
 * 3. hash SHA-256 incrémental du ciphertext pendant le chiffrement (ged-chiffree-4) ;
 * 4. envoi du blob en une requête unique (Blob assemblé) ou en parties successives ;
 * 5. téléchargement en flux, hash du ciphertext reçu, déchiffrement en flux ;
 *    le clair n'est livré (Blob final) qu'après la vérification du tag final.
 *    En attendant, il est retenu en mémoire (Blob) ou écrit dans un fichier
 *    temporaire de l'Origin Private File System (OPFS), sur disque.
 *
 * Opérations reçues : `{ op: 'scenario', tailleMio, envoi }` et
 * `{ op: 'alteration', tailleMio, alteration }` ; réponse `{ resultat }` ou `{ erreur }`.
 */
import * as openpgp from '/openpgp.mjs'
import { sha256 } from '/noble/sha2.js'

/** Un Mio. */
const MIO = 1024 * 1024

/** Taille d'une partie envoyée, ou d'un lot de Blob assemblé (16 Mio). */
const TAILLE_LOT = 16 * MIO

/** Configuration openpgp.js de 13.01 : SEIPD v2, AES-256-GCM, blocs de 2^18 octets. */
const CONFIG = { aeadProtect: true, preferredAEADAlgorithm: openpgp.enums.aead.gcm, aeadChunkSizeByte: 12 }

/**
 * Convertit des octets en hexadécimal.
 *
 * @param {Uint8Array} octets Octets à convertir.
 * @returns {string} Représentation hexadécimale.
 */
function hex(octets) {
	return Array.from(octets, (octet) => octet.toString(16).padStart(2, '0')).join('')
}

/**
 * Flux de clair pseudo-aléatoire, par blocs de 1 Mio, avec son hash calculé au fil de la lecture.
 * Un bloc aléatoire est recopié et numéroté, pour ne pas mesurer le coût de getRandomValues.
 *
 * @param {number} taille Taille totale, en octets.
 * @param {{ update: (donnees: Uint8Array) => unknown }} hash Hash incrémental du clair.
 * @returns {ReadableStream<Uint8Array>} Le flux de clair.
 */
function fluxClair(taille, hash) {
	const modele = new Uint8Array(MIO)
	for (let debut = 0; debut < MIO; debut += 65536) {
		crypto.getRandomValues(modele.subarray(debut, debut + 65536))
	}
	let produit = 0

	return new ReadableStream({
		pull(controleur) {
			if (produit >= taille) {
				controleur.close()

				return
			}
			const bloc = modele.slice(0, Math.min(MIO, taille - produit))
			new DataView(bloc.buffer).setFloat64(0, produit)
			hash.update(bloc)
			produit += bloc.length
			controleur.enqueue(bloc)
		},
	}, { highWaterMark: 1 })
}

/**
 * Lit un flux jusqu'au bout en regroupant les octets par lots d'environ 16 Mio.
 *
 * @param {ReadableStream<Uint8Array>} flux Flux à lire.
 * @param {(lot: Uint8Array[], taille: number) => Promise<void>} traiterLot Traitement de chaque lot complet ou final.
 * @param {(morceau: Uint8Array) => void} observer Appelé sur chaque morceau (hash incrémental).
 * @returns {Promise<number>} Nombre total d'octets lus.
 */
async function lireParLots(flux, traiterLot, observer) {
	const lecteur = flux.getReader()
	let lot = []
	let tailleLot = 0
	let total = 0
	for (;;) {
		const { done, value } = await lecteur.read()
		if (done) {
			break
		}
		observer(value)
		lot.push(value)
		tailleLot += value.length
		total += value.length
		if (tailleLot >= TAILLE_LOT) {
			await traiterLot(lot, tailleLot)
			lot = []
			tailleLot = 0
		}
	}
	if (tailleLot > 0) {
		await traiterLot(lot, tailleLot)
	}

	return total
}

/**
 * Vérifie une réponse HTTP.
 *
 * @param {Response} reponse Réponse reçue.
 * @returns {Response} La même réponse, si elle est en succès.
 */
function verifier(reponse) {
	if (!reponse.ok) {
		throw new Error(`HTTP ${reponse.status}`)
	}

	return reponse
}

/**
 * Chiffre un clair en flux et envoie le blob, en mesurant chaque étape.
 *
 * @param {string} id Identifiant du blob côté serveur.
 * @param {number} taille Taille du clair, en octets.
 * @param {'unique' | 'parties'} envoi Mode d'envoi.
 * @param {Uint8Array} cek Clé de contenu (session key).
 * @returns {Promise<object>} Mesures et hashs de l'étape.
 */
async function chiffrerEtEnvoyer(id, taille, envoi, cek) {
	const hashClair = sha256.create()
	const hashChiffre = sha256.create()
	const debut = performance.now()
	const message = await openpgp.createMessage({ binary: fluxClair(taille, hashClair), format: 'binary' })
	const chiffre = await openpgp.encrypt({
		message,
		sessionKey: { data: cek, algorithm: 'aes256', aeadAlgorithm: 'gcm' },
		format: 'binary',
		config: CONFIG,
	})

	let numero = 0
	const lots = []
	const tailleChiffree = await lireParLots(chiffre, async (lot) => {
		if (envoi === 'parties') {
			// Contre-pression : on n'avance qu'une fois la partie reçue par le serveur.
			verifier(await fetch(`/partie?id=${id}&n=${numero++}`, { method: 'POST', body: new Blob(lot) }))
		} else {
			// Lots convertis en Blob au fil de l'eau : le navigateur peut les sortir du tas JavaScript.
			lots.push(new Blob(lot))
		}
	}, (morceau) => hashChiffre.update(morceau))
	const finChiffrement = performance.now()

	if (envoi === 'unique') {
		verifier(await fetch(`/blob?id=${id}`, { method: 'PUT', body: new Blob(lots) }))
		lots.length = 0
	}
	const finEnvoi = performance.now()

	return {
		tailleChiffree,
		hashClair: hex(hashClair.digest()),
		hashChiffre: hex(hashChiffre.digest()),
		// En mode « parties », l'envoi est entrelacé avec le chiffrement.
		chiffrementMs: Math.round(finChiffrement - debut),
		envoiMs: Math.round(finEnvoi - finChiffrement),
		totalMs: Math.round(finEnvoi - debut),
		parties: numero,
	}
}

/**
 * Télécharge le blob en flux, le hash au passage et le déchiffre ; le clair
 * n'est assemblé en Blob livrable qu'une fois le flux terminé sans erreur,
 * donc après la vérification du tag final de SEIPD v2.
 *
 * @param {string} id Identifiant du blob.
 * @param {Uint8Array} cek Clé de contenu.
 * @param {TransformStream<Uint8Array, Uint8Array> | null} alteration Altération simulée du ciphertext reçu.
 * @param {'memoire' | 'opfs'} tampon Où retenir le clair avant la vérification du tag final.
 * @returns {Promise<object>} Mesures, hashs et taille du clair livré.
 */
async function telechargerEtDechiffrer(id, cek, alteration = null, tampon = 'memoire') {
	const hashChiffre = sha256.create()
	const hashClair = sha256.create()
	const debut = performance.now()
	const reponse = verifier(await fetch(`/blob?id=${id}`))
	let corps = reponse.body.pipeThrough(new TransformStream({
		transform(morceau, controleur) {
			hashChiffre.update(morceau)
			controleur.enqueue(morceau)
		},
	}))
	if (alteration) {
		corps = corps.pipeThrough(alteration)
	}

	const message = await openpgp.readMessage({ binaryMessage: corps })
	const { data } = await openpgp.decrypt({
		message,
		sessionKeys: { data: cek, algorithm: 'aes256' },
		format: 'binary',
		config: { allowUnauthenticatedStream: false },
	})

	let livre
	if (tampon === 'opfs') {
		// Fichier temporaire de l'OPFS, écrit en accès synchrone (Worker seulement).
		const racine = await navigator.storage.getDirectory()
		const poignee = await racine.getFileHandle(`${id}.clair`, { create: true })
		const acces = await poignee.createSyncAccessHandle()
		let position = 0
		try {
			await lireParLots(data, async (lot) => {
				for (const morceau of lot) {
					position += acces.write(morceau, { at: position })
				}
			}, (morceau) => hashClair.update(morceau))
			acces.flush()
		} finally {
			acces.close()
		}
		// Ici seulement, le flux s'est terminé sans erreur : le tag final est vérifié.
		livre = await poignee.getFile()
		await racine.removeEntry(`${id}.clair`)
	} else {
		const lots = []
		await lireParLots(data, async (lot) => {
			lots.push(new Blob(lot))
		}, (morceau) => hashClair.update(morceau))
		// Ici seulement, le flux s'est terminé sans erreur : le tag final est vérifié.
		livre = new Blob(lots, { type: 'application/octet-stream' })
	}

	return {
		telechargementDechiffrementMs: Math.round(performance.now() - debut),
		hashChiffreRecu: hex(hashChiffre.digest()),
		hashClairRecu: hex(hashClair.digest()),
		tailleLivree: livre.size,
	}
}

/**
 * Trousseau d'équipe (13.05) : un PKESK v6 par membre, sans toucher au blob.
 *
 * @param {Uint8Array} cek Clé de contenu.
 * @returns {Promise<object>} Temps et tailles des entrées.
 */
async function trousseau(cek) {
	const membres = await Promise.all(['autrice', 'chef', 'testeur'].map((nom) => openpgp.generateKey({
		type: 'curve25519',
		userIDs: [{ name: nom }],
		format: 'object',
		config: { v6Keys: true },
	})))
	const debut = performance.now()
	const entrees = await Promise.all(membres.map(({ publicKey }) => openpgp.encryptSessionKey({
		data: cek,
		algorithm: 'aes256',
		aeadAlgorithm: 'gcm',
		encryptionKeys: publicKey,
		format: 'binary',
	})))
	const finChiffrement = performance.now()

	// Le chef de projet retrouve la CEK avec sa clé privée.
	const [cle] = await openpgp.decryptSessionKeys({
		message: await openpgp.readMessage({ binaryMessage: entrees[1] }),
		decryptionKeys: membres[1].privateKey,
	})

	return {
		trousseauMs: Math.round(finChiffrement - debut),
		tailleEntrees: entrees.map((entree) => entree.length),
		cekRetrouvee: hex(cle.data) === hex(cek),
	}
}

/**
 * Altérations simulées du ciphertext pendant le téléchargement.
 *
 * @param {'octet' | 'troncature'} nature Octet inversé au milieu, ou derniers octets supprimés.
 * @param {number} taille Taille du ciphertext.
 * @returns {TransformStream<Uint8Array, Uint8Array>} Transformation à intercaler.
 */
function alterer(nature, taille) {
	const cible = Math.floor(taille / 2)
	let vu = 0

	return new TransformStream({
		transform(morceau, controleur) {
			const copie = morceau.slice()
			if (nature === 'octet' && cible >= vu && cible < vu + copie.length) {
				copie[cible - vu] ^= 0x01
			}
			if (nature === 'troncature') {
				// On coupe les 40 derniers octets (dernier tag de bloc et tag final).
				const garder = Math.max(0, Math.min(copie.length, taille - 40 - vu))
				vu += copie.length
				controleur.enqueue(copie.subarray(0, garder))

				return
			}
			vu += copie.length
			controleur.enqueue(copie)
		},
	})
}

/** Opérations du banc. */
const operations = {
	/**
	 * Aller-retour complet : chiffrement, envoi, téléchargement, déchiffrement.
	 *
	 * @param {{ tailleMio: number, envoi: 'unique' | 'parties', tampon: 'memoire' | 'opfs' }} parametres Taille, mode d'envoi et tampon du clair.
	 * @returns {Promise<object>} Mesures et contrôles.
	 */
	async scenario({ tailleMio, envoi, tampon }) {
		const id = crypto.randomUUID()
		const cek = crypto.getRandomValues(new Uint8Array(32))
		try {
			const aller = await chiffrerEtEnvoyer(id, tailleMio * MIO, envoi, cek)
			// Repère de phase pour le relevé de mémoire de mesurer.mjs.
			self.postMessage({ phase: 'retour' })
			const retour = await telechargerEtDechiffrer(id, cek, null, tampon)

			return {
				...aller,
				...retour,
				...(await trousseau(cek)),
				hashChiffreIdentique: aller.hashChiffre === retour.hashChiffreRecu,
				clairIdentique: aller.hashClair === retour.hashClairRecu && retour.tailleLivree === tailleMio * MIO,
			}
		} finally {
			await fetch(`/blob?id=${id}`, { method: 'DELETE' })
		}
	},

	/**
	 * Altère le ciphertext reçu et vérifie qu'aucun clair n'est livré.
	 *
	 * @param {{ tailleMio: number, alteration: 'octet' | 'troncature' }} parametres Taille et altération.
	 * @returns {Promise<object>} Clair livré ou erreur obtenue.
	 */
	async alteration({ tailleMio, alteration }) {
		const id = crypto.randomUUID()
		const cek = crypto.getRandomValues(new Uint8Array(32))
		try {
			const { tailleChiffree } = await chiffrerEtEnvoyer(id, tailleMio * MIO, 'unique', cek)
			try {
				const retour = await telechargerEtDechiffrer(id, cek, alterer(alteration, tailleChiffree))

				return { livre: true, tailleLivree: retour.tailleLivree }
			} catch (erreur) {
				return { livre: false, erreur: String(erreur?.message ?? erreur) }
			}
		} finally {
			await fetch(`/blob?id=${id}`, { method: 'DELETE' })
		}
	},
}

self.onmessage = async (evenement) => {
	const { op, ...parametres } = evenement.data
	try {
		self.postMessage({ resultat: await operations[op](parametres) })
	} catch (erreur) {
		self.postMessage({ erreur: String(erreur?.stack ?? erreur) })
	}
}
