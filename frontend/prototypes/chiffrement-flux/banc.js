/**
 * Fil principal du prototype (ged-chiffree-3) : il ne fait que relayer les
 * demandes de Playwright vers le Worker, comme la SPA le fera pour le Worker
 * crypto (13.04). Aucun octet de clair ni la CEK ne passent par ce fil.
 */

/**
 * Lance une opération dans un Worker neuf, arrêté ensuite pour rendre sa mémoire.
 *
 * @param {object} demande Opération et paramètres (`{ op, ... }`).
 * @returns {Promise<object>} Résultat de l'opération.
 */
window.lancer = (demande) => new Promise((resoudre, rejeter) => {
	const worker = new Worker('/banc.worker.js', { type: 'module' })
	window.phase = 'aller'
	worker.onmessage = ({ data }) => {
		// Repère de phase (aller, puis retour) lu par le relevé de mémoire.
		if (data.phase) {
			window.phase = data.phase

			return
		}
		worker.terminate()
		if (data.erreur) {
			rejeter(new Error(data.erreur))
		} else {
			resoudre(data.resultat)
		}
	}
	worker.onerror = (evenement) => {
		worker.terminate()
		rejeter(new Error(evenement.message ?? 'Erreur du Worker'))
	}
	worker.postMessage(demande)
})
