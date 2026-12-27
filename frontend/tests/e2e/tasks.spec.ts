/**
 * Phases et tâches de bout en bout (deroulement-1) : le chef de projet
 * désactive une phase et en ajoute une ; une tâche déclarée dans une phase
 * passe d'« À faire » à « Vérifiée » par la fiche, avec son résultat, et les
 * compteurs de l'onglet suivent. Une tâche libre se prend depuis sa carte, et
 * une fiche modifiée entre-temps avertit sans perdre la saisie (deroulement-2).
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Page } from '@playwright/test'
import fr from '../../src/i18n/locales/fr.json' with { type: 'json' }
import { activateAccount } from './activation'
import { expectNoAccessibilityViolations } from './accessibility'

const PASSWORD = 'girafe orange sous la pluie de mars'

/**
 * Crée un administrateur, l'organisation et le test, puis ouvre son déroulement.
 *
 * @param page Page Playwright.
 */
async function openProgress(page: Page): Promise<void> {
	const email = `e2e-taches-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin Tâches'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin Tâches.')).toBeVisible()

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
	await page.getByRole('link', { name: fr.testMenu.progress, exact: true }).click()
}

test('le chef de projet découpe le test en phases', async ({ page }) => {
	await openProgress(page)

	await expect(page.getByRole('tab', { name: '1. Reconnaissance 0/0' })).toBeVisible()
	await expect(page.getByRole('tab', { name: '5. Nettoyage 0/0' })).toBeVisible()
	// Le réglage des phases s'ouvre à la demande et se referme après l'enregistrement.
	const phases = page.getByRole('group', { name: fr.progress.phases.legend })
	await page.getByRole('button', { name: fr.progress.phases.open }).click()
	await phases.getByLabel('5. Nettoyage').uncheck()
	await page.getByRole('button', { name: fr.progress.phases.save }).click()
	await expect(page.getByText(fr.progress.phases.saved)).toBeVisible()
	await expect(page.getByRole('tab', { name: '5. Nettoyage 0/0' })).toHaveCount(0)
	await expect(phases).toHaveCount(0)

	await page.getByRole('button', { name: fr.progress.phases.open }).click()
	await page.getByLabel(fr.progress.phases.newName).fill('Rédaction du rapport')
	await page.getByRole('button', { name: fr.progress.phases.add }).click()
	await expect(page.getByText(fr.progress.phases.added)).toBeVisible()
	await expect(page.getByRole('tab', { name: '6. Rédaction du rapport 0/0' })).toBeVisible()

	// Une case changée et pas encore enregistrée survit à l'ajout d'une phase : le réglage reste ouvert.
	await expect(phases).toHaveCount(0)
	await page.getByRole('button', { name: fr.progress.phases.open }).click()
	await phases.getByLabel('4. Post-exploitation').uncheck()
	await page.getByLabel(fr.progress.phases.newName).fill('Restitution')
	await page.getByRole('button', { name: fr.progress.phases.add }).click()
	await expect(page.getByRole('tab', { name: '7. Restitution 0/0' })).toBeVisible()
	await expect(phases.getByLabel('4. Post-exploitation')).not.toBeChecked()
	await expect(page.getByRole('tab', { name: '4. Post-exploitation 0/0' })).toBeVisible()
	await expectNoAccessibilityViolations(page)
})

test('une tâche va d\'« À faire » à « Vérifiée » avec son résultat', async ({ page }) => {
	await openProgress(page)

	await page.getByRole('tab', { name: '3. Exploitation 0/0' }).click()
	await page.getByRole('button', { name: fr.tasks.newTask }).click()
	// Le formulaire des objectifs, masqué, porte les mêmes libellés : recherche limitée au formulaire de la tâche.
	const newTask = page.getByRole('group', { name: fr.tasks.newTaskLegend.replace('{phase}', 'Exploitation') })
	await newTask.getByLabel(fr.tasks.title, { exact: true }).fill('Injection SQL sur /api/accounts')
	await newTask.getByLabel(fr.tasks.description).fill('Paramètres de tri et de filtre.')
	await newTask.getByRole('button', { name: fr.tasks.create }).click()
	await expect(page.getByText(fr.tasks.created.replace('{reference}', 'T-001'))).toBeVisible()
	await expect(page.getByRole('tab', { name: '3. Exploitation 0/1' })).toBeVisible()
	const todo = page.getByRole('region', { name: fr.tasks.column.replace('{status}', fr.tasks.statuses.todo).replace('{count}', '1') })
	await expect(todo.getByText(fr.tasks.free)).toBeVisible()
	await expectNoAccessibilityViolations(page)

	await todo.getByRole('link', { name: 'T-001 Injection SQL sur /api/accounts' }).click()
	await expect(page.getByRole('heading', { name: 'T-001 — Injection SQL sur /api/accounts' })).toBeVisible()
	await expect(page.getByText('Paramètres de tri et de filtre.')).toBeVisible()

	// Changer le statut pendant une modification garde la saisie en cours.
	await page.getByRole('button', { name: fr.tasks.edit, exact: true }).click()
	await page.getByRole('textbox', { name: fr.tasks.description }).fill('Brouillon non enregistré')
	await page.getByRole('button', { name: fr.tasks.changeStatus }).click()
	await page.getByLabel(fr.tasks.targetStatus).selectOption({ label: fr.tasks.statuses.in_progress })
	await page.getByRole('button', { name: fr.tasks.applyStatus }).click()
	await expect(page.getByText(fr.tasks.statusChanged.replace('{status}', fr.tasks.statuses.in_progress))).toBeVisible()
	await expect(page.getByRole('textbox', { name: fr.tasks.description })).toHaveValue('Brouillon non enregistré')
	await page.getByRole('button', { name: fr.common.cancel, exact: true }).click()
	await expect(page.getByText('Paramètres de tri et de filtre.')).toBeVisible()

	// Blocage : motif obligatoire, affiché dans les détails.
	await page.getByRole('button', { name: fr.tasks.changeStatus }).click()
	await page.getByLabel(fr.tasks.targetStatus).selectOption({ label: fr.tasks.statuses.blocked })
	await page.getByLabel(fr.tasks.reason, { exact: true }).fill('Attente de l\'accord de l\'hébergeur')
	await page.getByRole('button', { name: fr.tasks.applyStatus }).click()
	await expect(page.getByText(fr.tasks.statusChanged.replace('{status}', fr.tasks.statuses.blocked))).toBeVisible()
	await expect(page.getByRole('definition').filter({ hasText: 'Attente de l\'accord de l\'hébergeur' })).toBeVisible()

	await page.getByRole('button', { name: fr.tasks.changeStatus }).click()
	await page.getByLabel(fr.tasks.targetStatus).selectOption({ label: fr.tasks.statuses.in_progress })
	await page.getByRole('button', { name: fr.tasks.applyStatus }).click()
	await expect(page.getByText(fr.tasks.statusChanged.replace('{status}', fr.tasks.statuses.in_progress))).toBeVisible()
	await page.getByRole('button', { name: fr.tasks.changeStatus }).click()
	await page.getByLabel(fr.tasks.targetStatus).selectOption({ label: fr.tasks.statuses.done })
	await page.getByLabel(fr.tasks.resultRequired).selectOption({ label: fr.tasks.resultHints.not_vulnerable })
	await page.getByRole('button', { name: fr.tasks.applyStatus }).click()
	await expect(page.getByText(fr.tasks.statusChanged.replace('{status}', fr.tasks.statuses.done))).toBeVisible()
	await expect(page.getByRole('definition').filter({ hasText: fr.tasks.results.not_vulnerable })).toBeVisible()

	await page.getByRole('button', { name: fr.tasks.changeStatus }).click()
	await page.getByLabel(fr.tasks.targetStatus).selectOption({ label: fr.tasks.statuses.verified })
	await page.getByRole('button', { name: fr.tasks.applyStatus }).click()
	await expect(page.getByText(fr.tasks.statusChanged.replace('{status}', fr.tasks.statuses.verified))).toBeVisible()

	// Temps passé saisi par la fiche (chef de projet : la tâche vérifiée reste modifiable).
	await page.getByRole('button', { name: fr.tasks.edit, exact: true }).click()
	await page.getByLabel(fr.tasks.timeSpentMinutes).fill('90')
	await page.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(page.getByText(fr.tasks.saved)).toBeVisible()
	await expect(page.getByRole('definition').filter({ hasText: '1 h 30' })).toBeVisible()
	await expectNoAccessibilityViolations(page)

	await page.getByRole('link', { name: fr.tasks.back }).click()
	await page.getByRole('tab', { name: '3. Exploitation 1/1' }).click()
	await expect(page.getByRole('region', { name: `${fr.tasks.column.replace('{status}', fr.tasks.statuses.verified).replace('{count}', '1')} · ${fr.tasks.column.replace('{status}', fr.tasks.statuses.abandoned).replace('{count}', '0')}` })
		.getByRole('link', { name: 'T-001 Injection SQL sur /api/accounts' })).toBeVisible()

	// Une phase qui contient une tâche reste active et est nommée ; les autres sont enregistrées.
	const phases = page.getByRole('group', { name: fr.progress.phases.legend })
	await page.getByRole('button', { name: fr.progress.phases.open }).click()
	await phases.getByLabel('3. Exploitation').uncheck()
	await phases.getByLabel('5. Nettoyage').uncheck()
	await page.getByRole('button', { name: fr.progress.phases.save }).click()
	await expect(page.getByRole('alert')).toContainText('Phases non modifiées : Exploitation.')
	await expect(page.getByRole('tab', { name: '5. Nettoyage 0/0' })).toHaveCount(0)
	await expect(phases.getByLabel('3. Exploitation')).toBeChecked()
})

test('une tâche libre se prend, et une modification concurrente est signalée', async ({ page, context }) => {
	await openProgress(page)

	await page.getByRole('tab', { name: '3. Exploitation 0/0' }).click()
	await page.getByRole('button', { name: fr.tasks.newTask }).click()
	const newTask = page.getByRole('group', { name: fr.tasks.newTaskLegend.replace('{phase}', 'Exploitation') })
	await newTask.getByLabel(fr.tasks.title, { exact: true }).fill('Contournement du MFA')
	await newTask.getByRole('button', { name: fr.tasks.create }).click()
	await page.getByRole('button', { name: fr.tasks.claimNamed.replace('{reference}', 'T-001') }).click()
	await expect(page.getByText(fr.tasks.claimed.replace('{reference}', 'T-001'))).toBeVisible()
	const link = page.getByRole('link', { name: 'T-001 Contournement du MFA' })
	await expect(page.getByRole('listitem').filter({ has: link })).toContainText('Admin Tâches')
	await page.getByLabel(fr.tasks.assigneeFilter).selectOption({ label: fr.tasks.freeOnly })
	await expect(link).toHaveCount(0)
	await page.getByLabel(fr.tasks.assigneeFilter).selectOption({ label: 'Admin Tâches' })
	await expectNoAccessibilityViolations(page)
	await link.click()

	// La fiche est modifiée dans un autre onglet pendant sa modification ici.
	await page.getByRole('button', { name: fr.tasks.edit, exact: true }).click()
	await page.getByRole('textbox', { name: fr.tasks.description }).fill('Saisie de cet onglet')
	const other = await context.newPage()
	await other.goto(page.url())
	await other.getByRole('button', { name: fr.tasks.edit, exact: true }).click()
	await other.getByLabel(fr.tasks.title, { exact: true }).fill('Contournement du MFA par relais')
	await other.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(other.getByText(fr.tasks.saved)).toBeVisible()
	await other.close()

	await page.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(page.getByRole('alert')).toContainText('Admin Tâches a modifié cette tâche depuis son ouverture')
	await expect(page.getByRole('alert')).toBeFocused()
	await expect(page.getByRole('heading', { name: 'T-001 — Contournement du MFA par relais' })).toBeVisible()
	await expect(page.getByRole('textbox', { name: fr.tasks.description })).toHaveValue('Saisie de cet onglet')
	await expectNoAccessibilityViolations(page)
	await page.getByRole('button', { name: fr.common.save, exact: true }).click()
	await expect(page.getByText(fr.tasks.saved)).toBeVisible()
	await expect(page.getByRole('alert')).toHaveCount(0)
	await expect(page.locator('.task-description')).toHaveText('Saisie de cet onglet')

	await page.getByRole('button', { name: fr.tasks.assignOpen }).click()
	const assignment = page.getByRole('group', { name: fr.tasks.assignLegend })
	await assignment.getByLabel('Admin Tâches').uncheck()
	await assignment.getByRole('button', { name: fr.tasks.assign }).click()
	await expect(page.getByText(fr.tasks.assigned)).toBeVisible()
	await expect(page.getByRole('button', { name: fr.tasks.claim, exact: true })).toBeVisible()
	await expectNoAccessibilityViolations(page)
})
