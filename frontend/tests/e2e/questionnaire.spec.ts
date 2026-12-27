/**
 * Questionnaire d'engagement (engagement-3, 11.05, maquette 03) : une
 * organisation créée reçoit le catalogue initial ; son administrateur y
 * ajoute une question. Le chef de projet remplit le questionnaire d'un test :
 * la rubrique « Applications » n'apparaît qu'une fois les applications
 * déclarées au périmètre, le bandeau propose les sous-modules du périmètre.
 * Le client final ne remplit que les questions ouvertes au client.
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Browser, type Page } from '@playwright/test'
import fr from '../../src/i18n/locales/fr.json' with { type: 'json' }
import { activateAccount } from './activation'
import { expectNoAccessibilityViolations } from './accessibility'

const PASSWORD = 'girafe orange sous la pluie de mars'

/**
 * Crée un compte par la commande d'administrateur, l'adapte au besoin, active
 * son coffre et le connecte.
 *
 * @param page Page Playwright.
 * @param name Nom affiché du compte.
 * @param adjust Code PHP exécuté sur `$user` avant l'activation.
 */
async function signedIn(page: Page, name: string, adjust = ''): Promise<void> {
	const email = `e2e-questionnaire-${randomUUID()}@example.org`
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
 * Texte d'un message avec ses paramètres nommés.
 *
 * @param message Message de fr.json.
 * @param values Paramètres.
 * @returns Le texte.
 */
function format(message: string, values: Record<string, string | number>): string {
	return Object.entries(values).reduce((text, [key, value]) => text.replaceAll(`{${key}}`, String(value)), message)
}

test('le questionnaire d’engagement suit le catalogue de l’organisation et les réponses', async ({ page, browser }: { page: Page, browser: Browser }) => {
	await signedIn(page, 'Admin questionnaire')
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	// Organisation créée : copie du catalogue initial, que l'administrateur complète.
	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: fr.catalogue.heading })).toBeVisible()
	const reportSection = page.locator('details', { has: page.locator('summary', { hasText: 'Rapport final' }) })
	await reportSection.locator('summary').click()
	await reportSection.getByRole('button', { name: fr.catalogue.addQuestion }).click()
	await page.getByLabel(fr.catalogue.label).fill('Langue du rapport ?')
	await page.getByLabel(fr.catalogue.answerType).selectOption('choice')
	await page.getByLabel(fr.catalogue.options).fill('fr | Français\nen | Anglais')
	await page.getByRole('button', { name: fr.common.save }).click()
	await expect(reportSection.getByText('Langue du rapport ?')).toBeVisible()
	await expectNoAccessibilityViolations(page)

	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Test externe du site vitrine')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Test externe du site vitrine` })).toBeVisible()

	// Questionnaire du test : la rubrique « Applications » suit le périmètre déclaré.
	await page.getByRole('link', { name: fr.testMenu.engagement, exact: true }).click()
	const themes = page.getByRole('region', { name: fr.questionnaire.themes })
	await expect(themes.getByRole('button', { name: /Test d’intrusion/ })).toBeVisible()
	await expect(themes.getByRole('button', { name: 'Applications', exact: true })).toHaveCount(0)
	await page.getByLabel('Pourquoi avez-vous besoin d’un test d’intrusion sur votre environnement ?').fill('Audit annuel avant la refonte')
	const scope = page.getByRole('group', { name: 'Quel est le périmètre du test ?' })
	await scope.getByLabel('Applications').check()
	await scope.getByLabel('Plages d’adresses IP').check()
	await expect(themes.getByRole('button', { name: 'Applications', exact: true })).toBeVisible()
	await page.getByRole('button', { name: fr.common.save }).click()
	await expect(page.getByRole('status').filter({ hasText: fr.common.saved })).toBeVisible()
	const suggestions = page.getByRole('region', { name: fr.questionnaire.suggestions.heading })
	await expect(suggestions.getByText(fr.questionnaire.modules.applications, { exact: true })).toBeVisible()
	await expect(suggestions.getByText(fr.questionnaire.modules.network, { exact: true })).toBeVisible()
	await expectNoAccessibilityViolations(page)

	// La question ajoutée au catalogue figure dans « Rapport final ».
	await themes.getByRole('button', { name: /Rapport final/ }).click()
	await page.getByRole('group', { name: 'Langue du rapport ?' }).getByLabel('Français').check()
	await page.getByRole('button', { name: fr.common.save }).click()
	await expect(page.getByText(format(fr.questionnaire.lastSaved, { name: 'Admin questionnaire', date: '' }).trim(), { exact: false })).toBeVisible()

	// Le client final ne remplit que les questions ouvertes au client.
	const context = await browser.newContext()
	const client = await context.newPage()
	await signedIn(client, 'Client questionnaire', `$user->forceFill(["is_instance_admin" => false])->save(); $user->tenants()->attach(App\\Models\\Tenant::where("name", "${organisation}")->firstOrFail()->id, ["role" => "client"]);`)
	await client.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await client.getByRole('link', { name: reference }).click()
	await client.getByRole('link', { name: fr.testMenu.engagement, exact: true }).click()
	await expect(client.getByLabel('Pourquoi avez-vous besoin d’un test d’intrusion sur votre environnement ?')).toBeDisabled()
	await client.getByRole('region', { name: fr.questionnaire.themes }).getByRole('button', { name: /Contacts d’urgence/ }).click()
	await expect(client.getByText(fr.questionnaire.clientNote)).toBeVisible()
	await client.getByLabel(/En cas de problème majeur/).fill('Astreinte sécurité : 01 23 45 67 89')
	await client.getByRole('button', { name: fr.common.save }).click()
	await expect(client.getByRole('status').filter({ hasText: fr.common.saved })).toBeVisible()
	await expectNoAccessibilityViolations(client)
	await context.close()
})
