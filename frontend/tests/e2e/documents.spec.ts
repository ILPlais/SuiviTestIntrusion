/**
 * Dépôt d'une preuve chiffrée de bout en bout (ged-chiffree-3) : un chef de
 * projet ouvre un test (il entre dans l'équipe), dépose un fichier depuis
 * l'écran Documents ; le Worker le chiffre pour l'équipe et l'envoie par
 * parties, le serveur vérifie la taille et le hash, puis la preuve apparaît,
 * lisible par son auteur. Il l'ouvre (ged-chiffree-4) : déchiffrement dans le
 * Worker de session, aperçu du texte, téléchargement sous son nom d'origine.
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Page } from '@playwright/test'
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
	const email = `e2e-ged-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin GED'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin GED.')).toBeVisible()
}

test('un membre de l’équipe dépose une preuve chiffrée dans son navigateur', async ({ page }) => {
	await signedInAdmin(page)
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await page.getByRole('link', { name: fr.nav.organisations }).click()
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

	// Preuve en texte : 300 Kio, au-delà d'un bloc de chiffrement (256 Kio).
	await page.getByLabel(fr.documents.file).setInputFiles({
		name: 'dump-config-cms.txt',
		mimeType: 'text/plain',
		buffer: Buffer.from('DB_PASSWORD=secret\n'.repeat(16_000)),
	})
	await page.getByRole('button', { name: fr.documents.upload }).click()

	await expect(page.getByText(fr.documents.uploaded.replace('{name}', 'dump-config-cms.txt'))).toBeVisible({ timeout: 30_000 })
	const row = page.getByRole('row', { name: /dump-config-cms\.txt/ })
	await expect(row).toContainText('text/plain')
	await expect(row).toContainText(fr.documents.wholeTest)
	await expect(row).toContainText(fr.documents.readable)
	await expectNoAccessibilityViolations(page)

	// Lecture : aperçu en texte, puis téléchargement du clair.
	await row.getByRole('button', { name: 'dump-config-cms.txt' }).click()
	const preview = page.getByLabel(fr.documents.textPreview)
	await expect(preview).toContainText('DB_PASSWORD=secret', { timeout: 30_000 })
	await expectNoAccessibilityViolations(page)
	const download = page.waitForEvent('download')
	await page.getByRole('button', { name: fr.documents.download }).click()
	expect((await download).suggestedFilename()).toBe('dump-config-cms.txt')
})
