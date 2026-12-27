/**
 * Dépôt d'une preuve chiffrée de bout en bout (ged-chiffree-3) : un chef de
 * projet ouvre un test (il entre dans l'équipe), ouvre le formulaire de dépôt
 * de l'écran Documents et y dépose un fichier ; le Worker le chiffre pour l'équipe et l'envoie par
 * parties, le serveur vérifie la taille et le hash, puis la preuve apparaît,
 * lisible par son auteur. Il l'ouvre (ged-chiffree-4) : déchiffrement dans le
 * Worker de session, aperçu du texte, téléchargement sous son nom d'origine.
 *
 * Partage (ged-chiffree-5) : le chef de projet ouvre la preuve au client
 * final, la confirme dans l'encadré « Partages à traiter » après avoir vu
 * l'empreinte de sa clé ; le client la lit alors dans son propre navigateur.
 * Révocation forte (ged-chiffree-6) : le document est rechiffré dans le
 * navigateur du chef de projet et disparaît de la liste du client.
 *
 * Contrôle des fichiers (ged-chiffree-7, 13.08) : un exécutable déguisé est
 * refusé avant tout envoi ; accepté par l’organisation, il exige une
 * confirmation et porte l’étiquette « Contenu potentiellement malveillant ».
 *
 * Départ d'un utilisateur (ged-chiffree-9) : un document à détenteur unique
 * est signalé au chef de projet ; un testeur affecté reçoit la clé par
 * partage groupé ; à son retrait de l'équipe, l'impact est affiché et le
 * propriétaire rechiffre le document depuis « Rechiffrements à traiter ».
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Browser, type Page } from '@playwright/test'
import fr from '../../src/i18n/locales/fr.json' with { type: 'json' }
import { activateAccount } from './activation'
import { expectNoAccessibilityViolations } from './accessibility'

const PASSWORD = 'girafe orange sous la pluie de mars'

/**
 * Crée un administrateur, active son compte (paire de clés) et le connecte.
 *
 * @param page Page Playwright.
 */
async function signedInAdmin(page: Page): Promise<void> {
	await signedIn(page, 'Admin GED')
}

/**
 * Crée un compte par la commande d'administrateur, l'adapte au besoin (client
 * d'une organisation), active son coffre et le connecte.
 *
 * @param page Page Playwright.
 * @param name Nom affiché du compte.
 * @param adjust Code PHP exécuté sur `$user` avant l'activation, hors du filtre
 *   d'organisation (la console n'a pas d'utilisateur courant).
 */
async function signedIn(page: Page, name: string, adjust = ''): Promise<void> {
	const email = `e2e-ged-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, `--name=${name}`], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''
	if (adjust !== '') {
		execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Tenancy\\TenantAccess::withoutRestriction(function () { $user = App\\Models\\User::where("email", "${email}")->firstOrFail(); ${adjust} });`], { cwd: '../backend', encoding: 'utf8' })
	}

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText(`Bonjour ${name}.`)).toBeVisible()
}

/**
 * Crée une organisation et un test, puis ouvre l'écran Documents du test.
 *
 * @param page Page Playwright, connectée en administrateur.
 * @returns Nom de l'organisation et référence du test.
 */
async function openTestDocuments(page: Page): Promise<{ organisation: string, reference: string }> {
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: organisation })).toBeVisible()

	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Test externe du site vitrine')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Test externe du site vitrine` })).toBeVisible()

	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(page.getByText(fr.documents.empty)).toBeVisible()

	return { organisation, reference }
}

/**
 * Dépose une preuve en texte et attend qu'elle soit visible.
 *
 * @param page Page Playwright, sur l'écran Documents.
 * @param name Nom du fichier.
 * @param text Contenu du fichier.
 */
async function deposit(page: Page, name: string, text: string): Promise<void> {
	await page.getByRole('button', { name: fr.documents.openUpload }).click()
	await page.getByLabel(fr.documents.file).setInputFiles({ name, mimeType: 'text/plain', buffer: Buffer.from(text) })
	await page.getByRole('button', { name: fr.documents.upload }).click()
	await expect(page.getByText(fr.documents.uploaded.replace('{name}', name))).toBeVisible({ timeout: 30_000 })
}

test('un membre de l’équipe dépose une preuve chiffrée dans son navigateur', async ({ page }) => {
	await signedInAdmin(page)
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: organisation })).toBeVisible()

	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Test externe du site vitrine')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Test externe du site vitrine` })).toBeVisible()

	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(page.getByText(fr.documents.empty)).toBeVisible()
	await expectNoAccessibilityViolations(page)

	// Le formulaire de dépôt s'ouvre à la demande et se referme après le dépôt.
	await expect(page.getByLabel(fr.documents.file)).toHaveCount(0)
	await page.getByRole('button', { name: fr.documents.openUpload }).click()
	await expectNoAccessibilityViolations(page)

	// Preuve en texte : 300 Kio, au-delà d'un bloc de chiffrement (256 Kio).
	await page.getByLabel(fr.documents.file).setInputFiles({
		name: 'dump-config-cms.txt',
		mimeType: 'text/plain',
		buffer: Buffer.from('DB_PASSWORD=secret\n'.repeat(16_000)),
	})
	await page.getByRole('button', { name: fr.documents.upload }).click()

	await expect(page.getByText(fr.documents.uploaded.replace('{name}', 'dump-config-cms.txt'))).toBeVisible({ timeout: 30_000 })
	await expect(page.getByLabel(fr.documents.file)).toHaveCount(0)
	const row = page.getByRole('row', { name: /dump-config-cms\.txt/ })
	await expect(row).toContainText('text/plain')
	await expect(row).toContainText(fr.documents.wholeTest)
	await expect(row).toContainText(fr.documents.readable)
	await expectNoAccessibilityViolations(page)

	// Lecture : aperçu en texte, puis téléchargement du clair.
	await row.getByRole('button', { name: 'dump-config-cms.txt', exact: true }).click()
	const preview = page.getByLabel(fr.documents.textPreview)
	await expect(preview).toContainText('DB_PASSWORD=secret', { timeout: 30_000 })
	await expectNoAccessibilityViolations(page)
	const download = page.waitForEvent('download')
	await page.getByRole('button', { name: fr.documents.download }).click()
	expect((await download).suggestedFilename()).toBe('dump-config-cms.txt')
})

test('le chef de projet partage une preuve au client final, qui la lit, puis révoque son accès', async ({ page, browser }: { page: Page, browser: Browser }) => {
	await signedInAdmin(page)
	const { organisation, reference } = await openTestDocuments(page)
	await deposit(page, 'rapport-flash.txt', 'Injection SQL confirmée sur /login\n')

	// Le client final : compte de l'organisation, hors de l'équipe du test.
	const context = await browser.newContext()
	const client = await context.newPage()
	await signedIn(client, 'Cliente GED', `$user->forceFill(["is_instance_admin" => false])->save(); $user->tenants()->attach(App\\Models\\Tenant::where("name", "${organisation}")->firstOrFail()->id, ["role" => "client"]);`)

	// Accès accordé : une demande de partage part aux détenteurs.
	const row = page.getByRole('row', { name: /rapport-flash\.txt/ })
	await row.getByRole('button', { name: fr.documents.shares.manageFor.replace('{name}', 'rapport-flash.txt') }).click()
	await page.getByRole('button', { name: fr.documents.shares.open }).click()
	await page.getByLabel(fr.documents.shares.account).selectOption({ label: 'Cliente GED' })
	await page.getByRole('button', { name: fr.documents.shares.grant }).click()
	await expect(page.getByRole('heading', { name: fr.documents.shares.heading })).toBeVisible()
	await expect(page.getByRole('link', { name: fr.testMenu.documents })).toContainText('1')

	// Visible mais non déchiffrable tant que le partage n'est pas confirmé.
	// Navigation dans la SPA : recharger la page verrouillerait le coffre (Worker de session).
	await client.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await client.getByRole('link', { name: reference }).click()
	await client.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	const clientRow = client.getByRole('row', { name: /rapport-flash\.txt/ })
	await expect(clientRow).toContainText(fr.documents.shareRequested)

	// Le détenteur voit l'empreinte du bénéficiaire, puis partage.
	await expect(page.locator('.share-fingerprint')).toHaveText(/^([0-9A-F]{4} ?)+$/)
	await expectNoAccessibilityViolations(page)
	await page.getByRole('button', { name: fr.documents.shares.shareWith.replace('{name}', 'Cliente GED') }).click()
	await expect(page.getByText(fr.documents.shares.done.replace('{name}', 'Cliente GED'))).toBeVisible({ timeout: 30_000 })
	await expect(page.getByRole('heading', { name: fr.documents.shares.heading })).toHaveCount(0)

	await client.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await client.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(clientRow).toContainText(fr.documents.readable)
	await clientRow.getByRole('button', { name: 'rapport-flash.txt', exact: true }).click()
	await expect(client.getByLabel(fr.documents.textPreview)).toContainText('Injection SQL confirmée', { timeout: 30_000 })

	// Révocation forte (par défaut) : nouvelle clé, document rechiffré.
	await page.getByRole('button', { name: fr.documents.revocation.revokeFor.replace('{name}', 'Cliente GED') }).click()
	await expect(page.getByLabel(fr.documents.revocation.strong)).toBeChecked()
	await page.getByLabel(fr.documents.revocation.soft).check()
	await expect(page.getByText(fr.documents.revocation.softWarning)).toBeVisible()
	await page.getByLabel(fr.documents.revocation.strong).check()
	await expectNoAccessibilityViolations(page)
	await page.getByRole('button', { name: fr.documents.revocation.confirm }).click()
	await expect(page.getByText(fr.documents.revocation.strongDone.replace('{name}', 'Cliente GED'))).toBeVisible({ timeout: 60_000 })

	// Le chef de projet relit le document rechiffré ; le client ne le voit plus.
	await row.getByRole('button', { name: 'rapport-flash.txt', exact: true }).click()
	await expect(page.getByLabel(fr.documents.textPreview)).toContainText('Injection SQL confirmée', { timeout: 30_000 })
	await client.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await client.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(client.getByText(fr.documents.empty)).toBeVisible()
	await context.close()
})

test('un exécutable est refusé avant tout envoi, puis accepté avec confirmation et étiquette si l’organisation l’autorise', async ({ page }) => {
	await signedInAdmin(page)
	const { organisation } = await openTestDocuments(page)
	// En-tête PE (« MZ ») déguisé en image : le vrai type prime sur le nom (13.08).
	const executable = Buffer.concat([Buffer.from([0x4d, 0x5a, 0x90, 0x00]), Buffer.alloc(512)])

	await page.getByRole('button', { name: fr.documents.openUpload }).click()
	await page.getByLabel(fr.documents.file).setInputFiles({ name: 'capture.png', mimeType: 'image/png', buffer: executable })
	await expect(page.getByText(fr.documents.rejections.executable.replace('{name}', 'capture.png'))).toBeVisible()
	await expect(page.getByRole('button', { name: fr.documents.upload })).toBeDisabled()

	// L'organisation accepte les exécutables (paramètre de l'administrateur d'instance).
	execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Tenancy\\TenantAccess::withoutRestriction(function () { App\\Models\\Tenant::where("name", "${organisation}")->firstOrFail()->forceFill(["allow_executables" => true])->save(); });`], { cwd: '../backend', encoding: 'utf8' })
	// Navigation dans la SPA : recharger la page verrouillerait le coffre.
	await page.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(page.getByText(fr.documents.empty)).toBeVisible()

	await page.getByRole('button', { name: fr.documents.openUpload }).click()
	await page.getByLabel(fr.documents.file).setInputFiles({ name: 'outil.exe', mimeType: 'application/x-msdownload', buffer: executable })
	await expect(page.getByText(fr.documents.malicious.detected)).toBeVisible()
	await expect(page.getByRole('button', { name: fr.documents.upload })).toBeDisabled()
	await expectNoAccessibilityViolations(page)
	await page.getByLabel(fr.documents.malicious.confirm).check()
	await page.getByRole('button', { name: fr.documents.upload }).click()
	await expect(page.getByText(fr.documents.uploaded.replace('{name}', 'outil.exe'))).toBeVisible({ timeout: 30_000 })

	const row = page.getByRole('row', { name: /outil\.exe/ })
	await expect(row).toContainText(fr.documents.malicious.label)
	await expect(row).toContainText('application/octet-stream')
	await row.getByRole('button', { name: 'outil.exe', exact: true }).click()
	await expect(page.getByText(fr.documents.malicious.beforeDownload)).toBeVisible({ timeout: 30_000 })
})

test('au retrait d’un testeur, le propriétaire rechiffre les documents qu’il détenait', async ({ page, browser }: { page: Page, browser: Browser }) => {
	await signedInAdmin(page)
	const { organisation } = await openTestDocuments(page)
	await deposit(page, 'journal-scan.txt', 'Port 22 ouvert sur 203.0.113.7\n')

	// Seul l'auteur détient la clé : le document est signalé à la direction du test.
	await expect(page.getByRole('heading', { name: fr.documents.soleHolders.heading })).toBeVisible()
	await expect(page.getByRole('button', { name: fr.documents.soleHolders.purgeFor.replace('{name}', 'journal-scan.txt') })).toBeVisible()
	await expectNoAccessibilityViolations(page)

	// Un testeur de l'organisation, doté d'une clé, est affecté à l'équipe.
	const context = await browser.newContext()
	const tester = await context.newPage()
	await signedIn(tester, 'Testeur GED', `$user->forceFill(["is_instance_admin" => false])->save(); $user->tenants()->attach(App\\Models\\Tenant::where("name", "${organisation}")->firstOrFail()->id, ["role" => "tester"]);`)
	await page.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await page.getByRole('button', { name: fr.team.open }).click()
	await page.getByLabel(fr.team.addLabel).selectOption({ label: fr.team.candidate.replace('{name}', 'Testeur GED').replace('{role}', fr.roles.tester) })
	await page.getByRole('button', { name: fr.team.add }).click()
	await expect(page.getByText(fr.team.added)).toBeVisible()

	// Partage groupé : le testeur devient détenteur, le document n'a plus de détenteur unique.
	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await page.getByRole('button', { name: fr.documents.shares.shareWith.replace('{name}', 'Testeur GED') }).click()
	await expect(page.getByText(fr.documents.shares.done.replace('{name}', 'Testeur GED'))).toBeVisible({ timeout: 30_000 })
	await page.getByRole('link', { name: fr.testMenu.synthesis }).click()

	// Retrait : l'impact annonce le rechiffrement du test ouvert.
	await page.getByRole('button', { name: fr.team.remove.replace('{name}', 'Testeur GED') }).click()
	const dialog = page.getByRole('alertdialog')
	await expect(dialog).toContainText(fr.departure.openTests.split(' | ')[0])
	await expect(dialog).toContainText(fr.departure.noContent)
	await expectNoAccessibilityViolations(page)
	await dialog.getByRole('button', { name: fr.team.confirmRemoveButton }).click()
	await expect(page.getByText(fr.team.removed)).toBeVisible()

	// Le propriétaire rechiffre le document dans son navigateur, puis le relit.
	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(page.getByRole('heading', { name: fr.documents.reencryptions.heading })).toBeVisible()
	await expectNoAccessibilityViolations(page)
	await page.getByRole('button', { name: fr.documents.reencryptions.reencryptFor.replace('{name}', 'journal-scan.txt') }).click()
	await expect(page.getByText(fr.documents.reencryptions.done.replace('{name}', 'journal-scan.txt'))).toBeVisible({ timeout: 60_000 })
	await expect(page.getByRole('heading', { name: fr.documents.reencryptions.heading })).toHaveCount(0)
	const row = page.getByRole('row', { name: /journal-scan\.txt/ })
	await row.getByRole('button', { name: 'journal-scan.txt', exact: true }).click()
	await expect(page.getByLabel(fr.documents.textPreview)).toContainText('Port 22 ouvert', { timeout: 30_000 })
	await context.close()
})

test('mots-clés, commentaires, recherche et nouvelle version d’une preuve', async ({ page }) => {
	await signedInAdmin(page)
	await openTestDocuments(page)
	await deposit(page, 'regles-pare-feu.txt', 'permit any any\n')
	await deposit(page, 'scan-ports.txt', '22/tcp open\n')

	// Métadonnées en clair : l'avertissement est affiché avant chaque saisie.
	const list = page.getByRole('table', { name: fr.documents.caption })
	const row = list.getByRole('row', { name: /regles-pare-feu\.txt/ })
	await row.getByRole('button', { name: fr.documents.details.openFor.replace('{name}', 'regles-pare-feu.txt') }).click()
	const details = page.getByRole('region', { name: fr.documents.details.heading.replace('{name}', 'regles-pare-feu.txt') })
	await details.getByRole('button', { name: fr.documents.details.editKeywords }).click()
	await expect(details.getByText(fr.documents.details.clearWarning)).toBeVisible()
	await details.getByLabel(fr.documents.details.keywords).fill('Pare-feu, règles')
	await details.getByRole('button', { name: fr.documents.details.saveKeywords }).click()
	await expect(details.getByText('pare-feu', { exact: true })).toBeVisible()
	await details.getByRole('button', { name: fr.documents.details.openComment }).click()
	await expect(details.getByText(fr.documents.details.clearWarning)).toBeVisible()
	await expectNoAccessibilityViolations(page)
	await page.getByLabel(fr.documents.details.newComment).fill('Règle « permit any any » en tête de liste')
	await page.getByRole('button', { name: fr.documents.details.addComment }).click()
	await expect(page.getByText('Règle « permit any any » en tête de liste')).toBeVisible()
	await expectNoAccessibilityViolations(page)

	// Recherche sur les métadonnées : mot-clé, puis texte d'un commentaire.
	await page.getByLabel(fr.documents.search).fill('PARE-FEU')
	await page.getByRole('button', { name: fr.documents.searchButton }).click()
	await expect(list.getByRole('row', { name: /regles-pare-feu\.txt/ })).toBeVisible()
	await expect(list.getByRole('row', { name: /scan-ports\.txt/ })).toHaveCount(0)
	await page.getByLabel(fr.documents.search).fill('introuvable')
	await page.getByRole('button', { name: fr.documents.searchButton }).click()
	await expect(page.getByText(fr.documents.noMatch)).toBeVisible()
	await page.getByLabel(fr.documents.search).fill('')
	await page.getByRole('button', { name: fr.documents.searchButton }).click()
	await expect(list.getByRole('row', { name: /scan-ports\.txt/ })).toBeVisible()

	// Nouvelle version, chiffrée pour les détenteurs : l'ancienne reste lisible.
	await page.getByRole('button', { name: fr.documents.details.openVersion }).click()
	await page.getByLabel(fr.documents.details.newVersion).setInputFiles({ name: 'regles-pare-feu-v2.txt', mimeType: 'text/plain', buffer: Buffer.from('deny any any\n') })
	await page.getByRole('button', { name: fr.documents.details.uploadVersion }).click()
	await expect(page.getByText(fr.documents.details.versionUploaded.replace('{version}', '2'))).toBeVisible({ timeout: 30_000 })
	await expect(list.getByRole('row', { name: /regles-pare-feu-v2\.txt/ }).first()).toContainText('v2')
	const history = page.getByRole('table', { name: fr.documents.details.versionsCaption.replace('{name}', 'regles-pare-feu-v2.txt') })
	await expect(history.getByRole('row')).toHaveCount(3)
	await history.getByRole('button', { name: 'regles-pare-feu.txt', exact: true }).click()
	await expect(page.getByLabel(fr.documents.textPreview)).toContainText('permit any any', { timeout: 30_000 })
	await expectNoAccessibilityViolations(page)
})
