/**
 * Serveur du prototype de chiffrement en flux (ged-chiffree-3, 13.01).
 *
 * Il joue le rôle de l'API pour le banc d'essai : il sert la page, le Worker,
 * openpgp.js et `@noble/hashes`, reçoit le blob chiffré (requête unique ou
 * parties successives), l'écrit sur disque puis le restitue au téléchargement.
 * Il ne fait que copier des octets opaques, comme le fera Laravel.
 *
 * Usage : node serveur.mjs --port 8790 --stockage /chemin/vers/stockage
 */
import { createReadStream, createWriteStream, mkdirSync, rmSync, statSync } from 'node:fs'
import { readFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { dirname, join, normalize } from 'node:path'
import { pipeline } from 'node:stream/promises'
import { fileURLToPath } from 'node:url'
import { parseArgs } from 'node:util'

const ici = dirname(fileURLToPath(import.meta.url))
const modules = join(ici, '../../node_modules')
const { values: options } = parseArgs({
	options: {
		port: { type: 'string', default: '8790' },
		stockage: { type: 'string', default: join(ici, '.stockage') },
	},
})
mkdirSync(options.stockage, { recursive: true })

/** Fichiers statiques servis, avec leur type MIME. */
const statiques = {
	'/': { chemin: join(ici, 'index.html'), type: 'text/html; charset=utf-8' },
	'/banc.js': { chemin: join(ici, 'banc.js'), type: 'text/javascript' },
	'/banc.worker.js': { chemin: join(ici, 'banc.worker.js'), type: 'text/javascript' },
	'/openpgp.mjs': { chemin: join(modules, 'openpgp/dist/openpgp.min.mjs'), type: 'text/javascript' },
}

/**
 * Chemin d'un module ESM de `@noble/hashes`, borné à son dossier.
 *
 * @param {string} chemin Chemin demandé, sous /noble/.
 * @returns {string | null} Chemin du fichier, ou null s'il sort du dossier.
 */
function cheminNoble(chemin) {
	const racine = join(modules, '@noble/hashes')
	const fichier = normalize(join(racine, chemin.slice('/noble/'.length)))

	return fichier.startsWith(racine) && fichier.endsWith('.js') ? fichier : null
}

/**
 * Chemin du blob d'un identifiant ; l'identifiant est filtré pour rester dans le stockage.
 *
 * @param {string} identifiant Identifiant transmis par le banc.
 * @returns {string} Chemin du fichier.
 */
function cheminBlob(identifiant) {
	return join(options.stockage, `${identifiant.replace(/[^a-z0-9-]/gi, '')}.bin`)
}

createServer(async (requete, reponse) => {
	const url = new URL(requete.url ?? '/', 'http://localhost')
	// Isolation d'origine : permet performance.measureUserAgentSpecificMemory() dans Chrome.
	reponse.setHeader('Cross-Origin-Opener-Policy', 'same-origin')
	reponse.setHeader('Cross-Origin-Embedder-Policy', 'require-corp')

	try {
		const statique = statiques[url.pathname]
		const noble = url.pathname.startsWith('/noble/') ? cheminNoble(url.pathname) : null
		if (requete.method === 'GET' && (statique || noble)) {
			reponse.writeHead(200, { 'Content-Type': statique?.type ?? 'text/javascript' })
			reponse.end(await readFile(statique?.chemin ?? noble))

			return
		}

		const identifiant = url.searchParams.get('id') ?? ''

		// Requête unique : le corps entier est le blob.
		if (requete.method === 'PUT' && url.pathname === '/blob') {
			await pipeline(requete, createWriteStream(cheminBlob(identifiant)))
			reponse.writeHead(201).end(JSON.stringify({ taille: statSync(cheminBlob(identifiant)).size }))

			return
		}

		// Envoi découpé : chaque partie, numérotée dans l'ordre, est ajoutée à la fin du blob.
		if (requete.method === 'POST' && url.pathname === '/partie') {
			const numero = Number(url.searchParams.get('n'))
			await pipeline(requete, createWriteStream(cheminBlob(identifiant), { flags: numero === 0 ? 'w' : 'a' }))
			reponse.writeHead(204).end()

			return
		}

		if (requete.method === 'GET' && url.pathname === '/blob') {
			const chemin = cheminBlob(identifiant)
			reponse.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': statSync(chemin).size })
			await pipeline(createReadStream(chemin), reponse)

			return
		}

		if (requete.method === 'DELETE' && url.pathname === '/blob') {
			rmSync(cheminBlob(identifiant), { force: true })
			reponse.writeHead(204).end()

			return
		}

		reponse.writeHead(404).end()
	} catch (erreur) {
		console.error('❌ ', erreur)
		if (!reponse.headersSent) {
			reponse.writeHead(500)
		}
		reponse.end()
	}
}).listen(Number(options.port), () => console.log(`🚀 Banc de chiffrement en flux sur http://localhost:${options.port}`))
