/**
 * Banc de mesure du chiffrement en flux (ged-chiffree-3, 13.01, 13.06).
 *
 * Démarre serveur.mjs, puis, pour Chromium et Firefox (Playwright) et pour
 * chaque taille de 13.06 (100 Mio, 500 Mio, 1 Gio) et chaque mode d'envoi,
 * fait un aller-retour complet dans le Worker du banc. La mémoire est relevée
 * de l'extérieur : somme des PSS (/proc/<pid>/smaps_rollup) de tous les
 * processus du navigateur, toutes les 200 ms ; on retient le pic moins la
 * valeur au repos, pour l'aller (chiffrement et envoi) et pour le retour
 * (téléchargement, déchiffrement et clair livré). Linux seulement (WSL).
 *
 * Usage : node mesurer.mjs [--tailles 100,500,1024] [--navigateurs chromium,firefox]
 *   [--envois parties,unique] [--tampon memoire|opfs] [--persistant] [--sortie resultats.json]
 *
 * Avec --persistant, le navigateur tourne sur un profil sur disque, comme pour un
 * utilisateur réel ; la mémoire relevée est alors celle de tous les descendants
 * de ce processus Node (navigateur et serveur du banc).
 */
import { spawn } from 'node:child_process'
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parseArgs } from 'node:util'
import { chromium, firefox } from '@playwright/test'

const ici = dirname(fileURLToPath(import.meta.url))
const { values: options } = parseArgs({
	options: {
		tailles: { type: 'string', default: '100,500,1024' },
		navigateurs: { type: 'string', default: 'chromium,firefox' },
		envois: { type: 'string', default: 'parties,unique' },
		tampon: { type: 'string', default: 'memoire' },
		// Profil persistant : l'OPFS d'un contexte éphémère (navigation privée) reste en mémoire.
		persistant: { type: 'boolean', default: false },
		port: { type: 'string', default: '8790' },
		sortie: { type: 'string', default: join(ici, 'resultats.json') },
	},
})
const adresse = `http://localhost:${options.port}/`
const navigateurs = { chromium, firefox }

/**
 * Processus descendants d'un processus, lui compris.
 *
 * @param {number} racine PID du processus racine.
 * @returns {number[]} Les PID.
 */
function descendants(racine) {
	const parents = new Map()
	for (const entree of readdirSync('/proc')) {
		if (!/^\d+$/.test(entree)) {
			continue
		}
		try {
			// Champ 4 de /proc/<pid>/stat : PID du parent (après le nom entre parenthèses).
			const stat = readFileSync(`/proc/${entree}/stat`, 'utf8')
			parents.set(Number(entree), Number(stat.slice(stat.lastIndexOf(')') + 2).split(' ')[1]))
		} catch {
			// Processus terminé entre-temps.
		}
	}
	const trouves = [racine]
	for (let i = 0; i < trouves.length; i++) {
		for (const [pid, parent] of parents) {
			if (parent === trouves[i]) {
				trouves.push(pid)
			}
		}
	}

	return trouves
}

/**
 * Mémoire proportionnelle (PSS) totale d'un arbre de processus, en Mio.
 *
 * @param {number} racine PID du navigateur.
 * @returns {number} PSS en Mio.
 */
function pss(racine) {
	let kio = 0
	for (const pid of descendants(racine)) {
		try {
			const ligne = readFileSync(`/proc/${pid}/smaps_rollup`, 'utf8').match(/^Pss:\s+(\d+) kB/m)
			kio += Number(ligne?.[1] ?? 0)
		} catch {
			// Processus terminé entre-temps.
		}
	}

	return kio / 1024
}

/**
 * Exécute une demande dans une page neuve en relevant le pic de mémoire.
 *
 * @param {import('@playwright/test').Browser | import('@playwright/test').BrowserContext} navigateur Navigateur connecté, ou contexte persistant.
 * @param {number} pid PID du processus du navigateur.
 * @param {object} demande Demande transmise au Worker.
 * @returns {Promise<object>} Résultat, avec la mémoire au repos et au pic.
 */
async function executer(navigateur, pid, demande) {
	const page = await navigateur.newPage()
	page.setDefaultTimeout(0)
	await page.goto(adresse)
	await page.waitForFunction(() => typeof window.lancer === 'function')
	const repos = pss(pid)
	const pics = { aller: repos, retour: repos }
	let actif = true
	// Relevé séquentiel : la phase est lue dans la page, puis la mémoire mesurée.
	const releve = (async () => {
		while (actif) {
			const phase = await page.evaluate(() => window.phase).catch(() => null)
			if (phase in pics) {
				pics[phase] = Math.max(pics[phase], pss(pid))
			}
			await new Promise((resoudre) => setTimeout(resoudre, 200))
		}
	})()
	try {
		const resultat = await page.evaluate((d) => window.lancer(d), demande)

		return {
			...resultat,
			memoireReposMio: Math.round(repos),
			memoireAjoutAllerMio: Math.round(pics.aller - repos),
			memoireAjoutRetourMio: Math.round(pics.retour - repos),
		}
	} finally {
		actif = false
		await releve
		await page.close()
	}
}

const serveur = spawn(process.execPath, [join(ici, 'serveur.mjs'), '--port', options.port], { stdio: 'inherit' })
await new Promise((resoudre) => setTimeout(resoudre, 1000))

const resultats = []
try {
	for (const nom of options.navigateurs.split(',')) {
		let serveurNavigateur = null
		let profil = null
		let navigateur
		let pid
		let version
		if (options.persistant) {
			profil = mkdtempSync(join(tmpdir(), `banc-${nom}-`))
			navigateur = await navigateurs[nom].launchPersistentContext(profil)
			pid = process.pid
			version = `${navigateurs[nom].name()} (profil persistant)`
		} else {
			serveurNavigateur = await navigateurs[nom].launchServer()
			pid = serveurNavigateur.process().pid
			navigateur = await navigateurs[nom].connect(serveurNavigateur.wsEndpoint())
			version = navigateur.version()
		}
		try {
			for (const alteration of ['octet', 'troncature']) {
				const resultat = await executer(navigateur, pid, { op: 'alteration', tailleMio: 8, alteration })
				console.log(`🧪 ${nom} ${version}, altération « ${alteration} » :`, resultat.livre ? '❌ clair livré' : `✅ refusé (${resultat.erreur})`)
				resultats.push({ navigateur: nom, version, alteration, ...resultat })
			}
			for (const tailleMio of options.tailles.split(',').map(Number)) {
				for (const envoi of options.envois.split(',')) {
					const resultat = await executer(navigateur, pid, { op: 'scenario', tailleMio, envoi, tampon: options.tampon })
					console.log(`⏱️  ${nom} ${version}, ${tailleMio} Mio, envoi ${envoi}, tampon ${options.tampon} :`, JSON.stringify(resultat))
					resultats.push({ navigateur: nom, version, tailleMio, envoi, tampon: options.tampon, ...resultat })
				}
			}
		} finally {
			await navigateur.close()
			await serveurNavigateur?.close()
			if (profil) {
				rmSync(profil, { recursive: true, force: true })
			}
		}
	}
} finally {
	serveur.kill()
	writeFileSync(options.sortie, JSON.stringify(resultats, null, '\t'))
	console.log(`💾 Résultats écrits dans ${options.sortie}`)
}
