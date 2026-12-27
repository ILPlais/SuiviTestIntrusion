/**
 * CSP et Trusted Types sur le build de production (socle-6, 13.04), sous Chromium
 * et Firefox : la SPA compilée est servie par Laravel avec ses en-têtes ; le
 * parcours complet (activation avec paire de clés, connexion et déverrouillage
 * de la clé dans le Worker crypto) ne déclenche aucune
 * violation inattendue, et une charge XSS saisie s'affiche comme du texte.
 */
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { expect, test, type Page } from '@playwright/test'
import fr from '../../src/i18n/locales/fr.json' with { type: 'json' }
import { activateAccount } from '../e2e/activation'

const PASSWORD = 'girafe orange sous la pluie de mars'
const XSS = '<img src=x onerror="window.__xss=1">'

/** Violation relevée par l'événement securitypolicyviolation. */
interface Violation {
	directive: string
	blocked: string
	sample: string
}

test.beforeEach(async ({ page }) => {
	// Relevé des violations dans la page, avant tout script de la SPA.
	await page.addInitScript(() => {
		const store = window as unknown as { __violations: { directive: string, blocked: string, sample: string }[] }
		store.__violations = []
		document.addEventListener('securitypolicyviolation', (event) => {
			store.__violations.push({ directive: event.violatedDirective, blocked: event.blockedURI, sample: event.sample })
		})
	})
})

/**
 * Violations relevées, sans le refus attendu de la politique Trusted Types « vue ».
 *
 * @param page Page Playwright.
 * @returns Les violations inattendues.
 */
async function unexpectedViolations(page: Page): Promise<Violation[]> {
	const violations = await page.evaluate(() => (window as unknown as { __violations: Violation[] }).__violations)

	// Chromium et Firefox ne remplissent pas les mêmes champs pour ce refus.
	return violations.filter((violation) => {
		const policyCreation = violation.directive.startsWith('trusted-types') || violation.blocked === 'trusted-types-policy'
		const sample = violation.sample.trim()

		return !(policyCreation && (sample === '' || sample === 'vue'))
	})
}

test('la SPA compilée est servie avec la CSP de 13.04', async ({ page }) => {
	const response = await page.goto('/connexion')
	const policy = response?.headers()['content-security-policy'] ?? ''

	expect(policy).toContain("require-trusted-types-for 'script'")
	expect(policy).toContain("script-src 'self' 'wasm-unsafe-eval'")
	await expect(page.getByRole('heading', { name: fr.auth.loginHeading })).toBeVisible()
	expect(await unexpectedViolations(page)).toEqual([])
})

test('activation et connexion sans violation, charge XSS affichée comme texte', async ({ page }) => {
	const email = `e2e-csp-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, `--name=${XSS}`], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()

	// Le nom, une charge XSS, apparaît tel quel ; son gestionnaire ne s'exécute pas.
	await expect(page.getByText(`Bonjour ${XSS}.`)).toBeVisible()
	expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined()

	// La clé privée a été générée puis déverrouillée dans le Worker crypto, qui
	// charge openpgp.js depuis son propre fichier (ged-chiffree-1, 13.07).
	await page.getByRole('link', { name: fr.auth.security }).click()
	await expect(page.getByText(fr.vault.unlocked)).toBeVisible({ timeout: 30_000 })
	expect(await unexpectedViolations(page)).toEqual([])

	// Après rechargement, la session reste ouverte : les GET de même origine portent
	// un Referer malgré « Referrer-Policy: no-referrer », sans quoi Sanctum répond 401.
	await page.reload()
	await expect(page.getByRole('link', { name: fr.auth.security })).toBeVisible()
	await expect(page.getByRole('heading', { name: fr.auth.loginHeading })).toHaveCount(0)
})

test('diagramme Mermaid rendu sans violation, libellé hostile inerte (engagement-6)', async ({ page }) => {
	const email = `e2e-csp-mermaid-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin Mermaid'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin Mermaid.')).toBeVisible()

	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: organisation })).toBeVisible()
	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Diagramme')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Diagramme` })).toBeVisible()

	// Machine au nom hostile, échappée par le générateur puis rendue comme du texte.
	await page.getByRole('link', { name: fr.testMenu.scope, exact: true }).click()
	await page.getByRole('button', { name: fr.scope.addHost }).click()
	const addHost = page.getByRole('group', { name: fr.scope.addHost })
	await addHost.getByLabel(fr.scope.address).fill('203.0.113.10')
	await addHost.getByLabel(fr.scope.hostname).fill(XSS)
	await addHost.getByRole('button', { name: fr.scope.create }).click()
	await page.getByRole('tab', { name: fr.scope.tabs.diagram }).click()
	await page.getByRole('button', { name: fr.diagram.generate }).click()

	// Mermaid se charge depuis son propre fichier, calcule et insère le SVG sous Trusted Types.
	const figure = page.getByRole('figure', { name: fr.diagram.heading })
	await expect(figure.locator('svg')).toBeVisible({ timeout: 30_000 })
	await expect(figure).toContainText('203.0.113.10')
	await expect(figure.locator('img, script, foreignObject')).toHaveCount(0)

	// Source libre hostile, saisie sans échappement par un membre de l'équipe : directive
	// qui tente de rouvrir le HTML des libellés et d'affaiblir l'assainisseur, libellé
	// HTML, interaction. Mode strict, clés protégées, DOMPurify et Trusted Types la neutralisent.
	await page.getByLabel(fr.diagram.sourceLabel).fill([
		'%%{init: {"securityLevel": "loose", "htmlLabels": true, "flowchart": {"htmlLabels": true}, "dompurifyConfig": {"ADD_TAGS": ["foreignObject", "img"]}}}%%',
		'flowchart TB',
		'\tA["<img src=x onerror=window.__xss=1>"] --> B["noeud-final"]',
		'\tclick A call alert(1)',
	].join('\n'))
	await page.getByRole('button', { name: fr.diagram.preview }).click()
	await expect(figure).toContainText('noeud-final', { timeout: 30_000 })
	await expect(figure.locator('img, script, foreignObject')).toHaveCount(0)
	await figure.locator('g.node').first().click()
	expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined()
	expect(await unexpectedViolations(page)).toEqual([])
})

test('fichier Nmap XML analysé sous Trusted Types, valeurs hostiles inertes (deroulement-7)', async ({ page }) => {
	const email = `e2e-csp-nmap-${randomUUID()}@example.org`
	const output = execFileSync('php', ['artisan', 'suivi:create-admin', email, '--name=Admin Nmap'], { cwd: '../backend', encoding: 'utf8' })
	const token = /\/activation\/([A-Za-z0-9]{64})/.exec(output)?.[1] ?? ''
	const organisation = `Banque ${randomUUID().slice(0, 8)}`
	const reference = `PT-${randomUUID().slice(0, 8)}`

	await activateAccount(page, token, PASSWORD)
	await page.getByLabel(fr.auth.email).fill(email)
	await page.getByLabel(fr.auth.password).fill(PASSWORD)
	await page.getByRole('button', { name: fr.auth.login }).click()
	await expect(page.getByText('Bonjour Admin Nmap.')).toBeVisible()

	await page.getByRole('link', { name: fr.nav.organisations }).click()
	await page.getByRole('button', { name: fr.organisations.open }).click()
	await page.getByLabel(fr.organisations.name).fill(organisation)
	await page.getByRole('button', { name: fr.organisations.create }).click()
	await expect(page.getByRole('heading', { name: organisation })).toBeVisible()
	await page.getByRole('banner').getByRole('link', { name: fr.nav.tests, exact: true }).click()
	await page.getByRole('button', { name: fr.tests.newTest }).click()
	await page.getByLabel(fr.tests.organisation, { exact: true }).selectOption({ label: organisation })
	await page.getByLabel(fr.tests.reference, { exact: true }).fill(reference)
	await page.getByLabel(fr.tests.title, { exact: true }).fill('Balayage')
	await page.getByRole('button', { name: fr.tests.create }).click()
	await expect(page.getByRole('heading', { name: `${reference} — Balayage` })).toBeVisible()

	// Une machine incluse et une machine exclue du périmètre.
	await page.getByRole('link', { name: fr.testMenu.scope, exact: true }).click()
	await page.getByRole('button', { name: fr.scope.addHost }).click()
	const addHost = page.getByRole('group', { name: fr.scope.addHost })
	await addHost.getByLabel(fr.scope.address).fill('203.0.113.10')
	await addHost.getByRole('button', { name: fr.scope.create }).click()
	await expect(page.getByRole('rowheader', { name: /203\.0\.113\.10/ })).toBeVisible()
	// Le formulaire se referme après l'ajout : il se rouvre pour la seconde machine.
	await page.getByRole('button', { name: fr.scope.addHost }).click()
	await addHost.getByLabel(fr.scope.address).fill('203.0.113.30')
	await addHost.getByLabel(fr.scope.includedField).uncheck()
	await addHost.getByRole('button', { name: fr.scope.create }).click()
	await expect(page.getByRole('rowheader', { name: /203\.0\.113\.30/ })).toBeVisible()

	// Une tâche, depuis laquelle le fichier est importé.
	await page.getByRole('link', { name: fr.testMenu.progress, exact: true }).click()
	await page.getByRole('tab', { name: '1. Reconnaissance 0/0' }).click()
	await page.getByRole('button', { name: fr.tasks.newTask }).click()
	const newTask = page.getByRole('group', { name: fr.tasks.newTaskLegend.replace('{phase}', 'Reconnaissance') })
	await newTask.getByLabel(fr.tasks.title, { exact: true }).fill('Balayage réseau')
	await newTask.getByRole('button', { name: fr.tasks.create }).click()
	await page.getByRole('link', { name: 'T-001 Balayage réseau' }).click()
	await expect(page.getByRole('heading', { name: 'T-001 — Balayage réseau' })).toBeVisible()

	// DOMParser reçoit le texte par la politique `sti-xml` : la politique
	// `default` l'assainirait comme du HTML et l'élément racine serait perdu.
	await page.getByRole('button', { name: fr.nmap.open }).click()
	await page.getByLabel(/^Fichier Nmap XML/).setInputFiles({
		name: 'scan.xml',
		mimeType: 'text/xml',
		buffer: Buffer.from(`<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE nmaprun>
<nmaprun scanner="nmap" args="nmap -sV 203.0.113.0/24" start="1766386800" version="7.95">
<host><status state="up"/><address addr="203.0.113.10" addrtype="ipv4"/>
<ports><port protocol="tcp" portid="22"><state state="open"/><service name="ssh" product="OpenSSH"/></port></ports></host>
<host><status state="up"/><address addr="203.0.113.30" addrtype="ipv4"/></host>
<host><status state="up"/><address addr="203.0.113.99" addrtype="ipv4"/><hostnames><hostname name="${XSS.replace(/</g, '&lt;').replace(/"/g, '&quot;')}"/></hostnames></host>
<runstats><finished time="1766387040"/></runstats></nmaprun>`),
	})
	await expect(page.getByText('nmap -sV 203.0.113.0/24')).toBeVisible()
	await expect(page.getByText(fr.nmap.matched.replace('{count}', '2'))).toBeVisible()
	await expect(page.getByText(`203.0.113.99 (${XSS})`)).toBeVisible()
	await page.getByRole('button', { name: fr.nmap.import }).click()
	await expect(page.getByText(fr.nmap.imported.replace('{reference}', 'X-001'))).toBeVisible({ timeout: 30_000 })
	expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined()
	expect(await unexpectedViolations(page)).toEqual([])
})
