/**
 * Périmètre applicatif et ressources cloud de bout en bout (engagement-7) : un
 * administrateur active les sous-modules Applications et Cloud du test, déclare
 * une ressource cloud sans autorisation, une API hébergée sur cette ressource
 * et un compte de test de l'API, dont il chiffre le secret dans la GED puis
 * l'affiche. Au passage du test « En cours », la fiche signale l'autorisation
 * manquante ; une fois tracée, l'alerte disparaît.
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
	const email = `e2e-applications-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin Applications'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email, { exact: true }).fill(email)
	await page.getByLabel(fr.auth.password, { exact: true }).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin Applications.')).toBeVisible()
}

/**
 * Remplace le paramètre `{label}` d'un libellé.
 *
 * @param message Libellé de fr.json.
 * @param label Valeur du paramètre.
 * @returns Le libellé complété.
 */
function withLabel(message: string, label: string): string {
	return message.replace('{label}', label)
}

test('un administrateur déclare applications, ressources cloud et secret d\'un compte', async ({ page }) => {
	await signedInAdmin(page)
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name, { exact: true }).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: organisation })).toBeVisible()

	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Test de la banque en ligne')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Test de la banque en ligne` })).toBeVisible()

	// Sous-modules : les onglets Applications et Cloud n'apparaissent qu'activés.
	await page.getByRole('link', { name: fr.testMenu.scope, exact: true }).click()
	await expect(page.getByRole('tab', { name: /^Applications/ })).toHaveCount(0)
	await page.getByRole('button', { name: fr.scope.openModules }).click()
	const modules = page.getByRole('group', { name: fr.scope.modules.legend })
	await modules.getByLabel(fr.questionnaire.modules.applications, { exact: true }).check()
	await modules.getByLabel(fr.questionnaire.modules.cloud, { exact: true }).check()
	await page.getByRole('button', { name: fr.scope.modules.save }).click()
	await expect(page.getByRole('status').filter({ hasText: fr.scope.modules.saved })).toBeVisible()
	await expect(modules).toHaveCount(0)

	// Ressource cloud sans autorisation tracée.
	await page.getByRole('tab', { name: /^Cloud et SaaS/ }).click()
	await page.getByRole('button', { name: fr.cloud.add }).click()
	const addCloud = page.getByRole('group', { name: fr.cloud.add })
	await addCloud.getByLabel(fr.cloud.provider, { exact: true }).selectOption({ label: fr.cloud.providers.aws })
	await addCloud.getByLabel(fr.cloud.identifier, { exact: true }).fill('123456789012')
	await addCloud.getByLabel(fr.cloud.regions, { exact: true }).fill('eu-west-3')
	await addCloud.getByLabel(fr.cloud.costConstraints, { exact: true }).fill('Pas de test de charge')
	await addCloud.getByRole('button', { name: fr.scope.create }).click()
	const resource = page.getByRole('row').filter({ hasText: '123456789012' })
	await expect(resource.getByRole('cell', { name: fr.cloud.authorizationMissing })).toBeVisible()

	// API hébergée sur la ressource cloud.
	await page.getByRole('tab', { name: /^Applications/ }).click()
	await page.getByRole('button', { name: fr.applications.add }).click()
	const addApplication = page.getByRole('group', { name: fr.applications.add, exact: true })
	await addApplication.getByLabel(fr.applications.kind, { exact: true }).selectOption({ label: fr.applications.kinds.api })
	await addApplication.getByLabel(fr.applications.url, { exact: true }).fill('https://api.banque.example')
	await addApplication.getByLabel(fr.applications.environment, { exact: true }).selectOption({ label: fr.applications.environments.staging })
	await addApplication.getByLabel(fr.applications.documentations.openapi, { exact: true }).check()
	await addApplication.getByLabel(fr.applications.excludedFunctions, { exact: true }).fill('Virements réels')
	await addApplication.getByLabel(fr.applications.hosting, { exact: true }).selectOption({ label: fr.applications.hostingCloud.replace('{label}', '123456789012') })
	await addApplication.getByRole('button', { name: fr.scope.create }).click()
	const application = page.getByRole('row').filter({ hasText: 'https://api.banque.example' })
	await expect(application.getByRole('cell', { name: '123456789012' })).toBeVisible()
	await expect(application.getByRole('cell', { name: fr.applications.documentations.openapi })).toBeVisible()
	await expectNoAccessibilityViolations(page)

	// Compte de test de l'API et son secret, chiffré dans la GED.
	await page.getByRole('tab', { name: /^Réseau/ }).click()
	await page.getByRole('button', { name: fr.scope.addAccount }).click()
	const addAccount = page.getByRole('group', { name: fr.scope.addAccount })
	await addAccount.getByLabel(fr.scope.username, { exact: true }).fill('admin.api')
	await addAccount.getByLabel(fr.scope.roleDescription, { exact: true }).fill('Administrateur')
	await addAccount.getByLabel(fr.scope.accountParent, { exact: true }).selectOption({ label: fr.scope.parentApplication.replace('{label}', 'https://api.banque.example') })
	await addAccount.getByRole('button', { name: fr.scope.create }).click()
	const account = page.getByRole('row').filter({ hasText: 'admin.api' })
	await expect(account.getByRole('cell', { name: 'https://api.banque.example' })).toBeVisible()

	await account.getByRole('button', { name: `${fr.secrets.set} ${withLabel(fr.secrets.of, 'admin.api')}` }).click()
	await account.getByLabel(withLabel(fr.secrets.label, 'admin.api'), { exact: true }).fill('Pa55-API!')
	await account.getByRole('button', { name: fr.secrets.encrypt }).click()
	await expect(account.getByRole('status')).toHaveText(fr.secrets.saved)
	await account.getByRole('button', { name: `${fr.secrets.show} ${withLabel(fr.secrets.of, 'admin.api')}` }).click()
	await expect(account.locator('code')).toHaveText('Pa55-API!')
	await account.getByRole('button', { name: `${fr.secrets.hide} ${withLabel(fr.secrets.of, 'admin.api')}` }).click()
	await expect(account.locator('code')).toHaveCount(0)
	await expectNoAccessibilityViolations(page)

	// Le secret figure dans la GED, lié au compte.
	await page.getByRole('link', { name: fr.testMenu.documents, exact: true }).click()
	await expect(page.getByRole('row').filter({ hasText: 'secret-admin.api.txt' }).getByRole('cell', { name: fr.documents.accountSecret })).toBeVisible()

	// Passage « En cours » : l'autorisation manquante est signalée.
	await page.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await page.getByRole('button', { name: fr.tests.openStatus, exact: true }).click()
	await page.getByLabel(fr.tests.newStatus, { exact: true }).selectOption({ label: fr.tests.statuses.in_progress })
	const alert = page.getByRole('alert').filter({ hasText: fr.tests.missingAuthorizations })
	await expect(alert.getByRole('listitem')).toHaveText(['123456789012'])

	// Autorisation tracée : l'alerte disparaît.
	await page.getByRole('link', { name: fr.testMenu.scope, exact: true }).click()
	await page.getByRole('tab', { name: /^Cloud et SaaS/ }).click()
	await resource.getByRole('button', { name: withLabel(fr.scope.editObject, '123456789012') }).click()
	const editCloud = page.getByRole('group', { name: withLabel(fr.scope.editing, '123456789012') })
	await editCloud.getByLabel(fr.cloud.authorizationReference, { exact: true }).fill('AWS-PT-2026-42')
	await editCloud.getByLabel(fr.cloud.authorizationDate, { exact: true }).fill('2026-12-18')
	await editCloud.getByRole('button', { name: fr.common.save }).click()
	await expect(resource.getByRole('cell', { name: 'AWS-PT-2026-42 du 18/12/2026' })).toBeVisible()
	await page.getByRole('link', { name: fr.testMenu.synthesis }).click()
	await page.getByRole('button', { name: fr.tests.openStatus, exact: true }).click()
	await page.getByLabel(fr.tests.newStatus, { exact: true }).selectOption({ label: fr.tests.statuses.in_progress })
	await expect(page.getByRole('alert').filter({ hasText: fr.tests.missingAuthorizations })).toHaveCount(0)
})
