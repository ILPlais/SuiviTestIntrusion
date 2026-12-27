/**
 * Préparation d'un test de bout en bout (engagement-6) : diagramme du réseau
 * généré depuis le périmètre, méthodologies avec alerte et correspondance des
 * phases, objectifs numérotés sans réattribution.
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Page } from '@playwright/test'
import fr from '../../src/i18n/locales/fr.json' with { type: 'json' }
import { activateAccount } from './activation'
import { expectNoAccessibilityViolations } from './accessibility'

const PASSWORD = 'girafe orange sous la pluie de mars'

/**
 * Crée un administrateur, l'organisation et le test, puis ouvre le test.
 *
 * @param page Page Playwright.
 * @returns La référence du test.
 */
async function openNewTest(page: Page): Promise<string> {
	const email = `e2e-preparation-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin Préparation'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin Préparation.')).toBeVisible()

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

	return reference
}

test('le diagramme du réseau se génère depuis le périmètre et s\'enregistre', async ({ page }) => {
	await openNewTest(page)

	await page.getByRole('link', { name: fr.testMenu.scope, exact: true }).click()
	await page.getByRole('button', { name: fr.scope.addHost }).click()
	const addHost = page.getByRole('group', { name: fr.scope.addHost })
	await addHost.getByLabel(fr.scope.address).fill('203.0.113.10')
	await addHost.getByLabel(fr.scope.hostname).fill('srv-web01')
	await addHost.getByRole('button', { name: fr.scope.create }).click()
	await expect(page.getByRole('rowheader', { name: /srv-web01/ })).toBeVisible()
	await page.getByRole('button', { name: fr.scope.addService }).click()
	const addService = page.getByRole('group', { name: fr.scope.addService })
	await addService.getByLabel(fr.scope.port).fill('443')
	await addService.getByLabel(fr.scope.serviceName).fill('https')
	await addService.getByRole('button', { name: fr.scope.create }).click()
	await expect(page.getByRole('listitem').filter({ hasText: '443/tcp https' })).toBeVisible()

	await page.getByRole('tab', { name: fr.scope.tabs.diagram }).click()
	await expect(page.getByText(fr.diagram.emptyManage)).toBeVisible()
	await expect(page.getByLabel(fr.diagram.sourceLabel)).toHaveCount(0)
	await page.getByRole('button', { name: fr.diagram.generate }).click()
	await expect(page.getByLabel(fr.diagram.sourceLabel)).toHaveValue(/srv-web01<br\/>203\.0\.113\.10<br\/>443\/tcp https/)
	const figure = page.getByRole('figure', { name: fr.diagram.heading })
	await expect(figure.locator('svg')).toBeVisible({ timeout: 30_000 })
	await expect(figure).toContainText('srv-web01')
	// Libellés en texte SVG : les sauts de ligne deviennent des lignes, pas du texte « <br/> ».
	await expect(figure).not.toContainText('<br')
	await page.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(page.getByText(fr.common.saved)).toBeVisible()
	await expect(page.getByLabel(fr.diagram.sourceLabel)).toHaveCount(0)
	await expectNoAccessibilityViolations(page)

	// Source invalide : message de Mermaid affiché comme du texte, rien d'enregistré.
	await page.getByRole('button', { name: fr.diagram.edit }).click()
	await page.getByLabel(fr.diagram.sourceLabel).fill('flowchart TB\n\ta --> ')
	await page.getByRole('button', { name: fr.diagram.preview }).click()
	await expect(page.getByRole('alert')).toContainText(fr.diagram.invalid.replace('{error}', '').trim())

	// Après rechargement, le diagramme enregistré s'affiche seul ; sa source s'ouvre à la demande.
	await page.reload()
	await page.getByRole('tab', { name: fr.scope.tabs.diagram }).click()
	await expect(page.getByRole('figure', { name: fr.diagram.heading }).locator('svg')).toBeVisible({ timeout: 30_000 })
	await page.getByRole('button', { name: fr.diagram.edit }).click()
	await expect(page.getByLabel(fr.diagram.sourceLabel)).toHaveValue(/srv-web01/)
})

test('les méthodologies signalent une méthodologie non maintenue et rattachent les phases', async ({ page }) => {
	await openNewTest(page)

	await page.getByRole('link', { name: fr.testMenu.engagement, exact: true }).click()
	await page.getByRole('tab', { name: fr.engagement.tabs.methodologies }).click()
	await expect(page.getByText(fr.methodologies.empty)).toBeVisible()

	await page.getByRole('button', { name: fr.methodologies.declare }).click()
	await page.getByLabel(fr.methodologies.choose).selectOption({ label: 'PTES' })
	await expect(page.getByRole('alert')).toContainText(fr.methodologies.warnings.unmaintained.replace('{name}', 'PTES'))
	await page.getByRole('button', { name: fr.methodologies.declareButton, exact: true }).click()
	await expect(page.getByText(fr.methodologies.declared)).toBeVisible()
	const row = page.getByRole('row').filter({ hasText: 'PTES' })
	await expect(row.getByRole('cell', { name: 'v1.1' })).toBeVisible()
	await expect(row.getByText(fr.methodologies.maintenances.unmaintained)).toBeVisible()
	await expect(row.getByText('Énumération → Vulnerability Analysis')).toBeVisible()

	// PTES ne se déclare qu'une fois ; la modification remplace la déclaration ouverte.
	const choice = page.getByLabel(fr.methodologies.choose)
	await expect(choice).toHaveCount(0)
	await page.getByRole('button', { name: fr.methodologies.declare }).click()
	await expect(choice).toBeVisible()
	await expect(choice.locator('option', { hasText: 'PTES' })).toHaveCount(0)
	await row.getByRole('button', { name: fr.methodologies.editNamed.replace('{name}', 'PTES') }).click()
	await expect(choice).toHaveCount(0)

	// La correspondance du nettoyage se complète.
	await page.getByRole('textbox', { name: 'Nettoyage' }).fill('Reporting')
	await page.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(row.getByText('Nettoyage → Reporting')).toBeVisible()
	await expectNoAccessibilityViolations(page)
})

test('les objectifs sont numérotés et un numéro supprimé n\'est pas réattribué', async ({ page }) => {
	await openNewTest(page)

	await page.getByRole('link', { name: fr.testMenu.progress, exact: true }).click()
	await expect(page.getByText(fr.objectives.empty)).toBeVisible()

	for (const title of ['Prendre la main sur le site vitrine', 'Lire les données d\'un autre client']) {
		await page.getByRole('button', { name: fr.objectives.add }).click()
		await page.getByLabel(fr.objectives.title).fill(title)
		await page.getByRole('button', { name: fr.objectives.create, exact: true }).click()
		await expect(page.getByRole('cell', { name: title })).toBeVisible()
		await expect(page.getByLabel(fr.objectives.title)).toHaveCount(0)
	}
	await expect(page.getByRole('tab', { name: 'Objectifs (2)' })).toBeVisible()

	page.once('dialog', (dialog) => dialog.accept())
	await page.getByRole('button', { name: fr.objectives.deleteNamed.replace('{reference}', 'O-2') }).click()
	await expect(page.getByText(fr.objectives.deleted)).toBeVisible()

	await page.getByRole('button', { name: fr.objectives.add }).click()
	await page.getByLabel(fr.objectives.title).fill('Atteindre le réseau interne')
	await page.getByRole('button', { name: fr.objectives.create, exact: true }).click()
	await expect(page.getByRole('row').filter({ hasText: 'Atteindre le réseau interne' }).getByRole('rowheader')).toHaveText('O-3')
	await expect(page.getByRole('tab', { name: 'Objectifs (2)' })).toBeVisible()
	await expectNoAccessibilityViolations(page)
})
