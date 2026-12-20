/**
 * Phases et tâches (deroulement-1) : nom affiché d'une phase, ajoutée ou par
 * défaut ; tâches rangées par statut dans l'ordre des colonnes ; temps passé
 * écrit en heures et minutes.
 */
import { describe, expect, it } from 'vitest'
import { formatDuration, groupByStatus, phaseLabel, type Task, type TaskStatus } from '../../src/api/tasks'

/**
 * Tâche minimale.
 *
 * @param number Numéro de la tâche.
 * @param status Statut de la tâche.
 * @returns La tâche.
 */
function task(number: number, status: TaskStatus): Task {
	return { id: `T${number}`, number, reference: `T-${String(number).padStart(3, '0')}`, status } as Task
}

/**
 * Traduction factice : rend la clé demandée.
 *
 * @param key Clé de traduction.
 * @returns La clé, préfixée.
 */
function translate(key: string): string {
	return `traduit:${key}`
}

describe('phaseLabel', () => {
	it('nomme une phase par défaut par son code traduit, une phase ajoutée par son nom', () => {
		expect(phaseLabel({ code: 'exploitation', name: null }, translate)).toBe('traduit:tests.phaseNames.exploitation')
		expect(phaseLabel({ code: 'reconnaissance' }, translate)).toBe('traduit:tests.phaseNames.reconnaissance')
		expect(phaseLabel({ code: 'custom', name: 'Rapport' }, translate)).toBe('Rapport')
	})
})

describe('groupByStatus', () => {
	it('range les tâches par statut, chaque colonne dans l\'ordre des numéros', () => {
		const groups = groupByStatus([task(3, 'todo'), task(1, 'todo'), task(2, 'blocked'), task(4, 'abandoned')])

		expect(Object.keys(groups)).toEqual(['todo', 'in_progress', 'blocked', 'done', 'verified', 'abandoned'])
		expect(groups.todo.map((entry) => entry.reference)).toEqual(['T-001', 'T-003'])
		expect(groups.blocked.map((entry) => entry.reference)).toEqual(['T-002'])
		expect(groups.abandoned.map((entry) => entry.reference)).toEqual(['T-004'])
		expect(groups.in_progress).toEqual([])
	})
})

describe('formatDuration', () => {
	it('écrit une durée en heures et minutes', () => {
		expect(formatDuration(0)).toBe('0 h 00')
		expect(formatDuration(220)).toBe('3 h 40')
		expect(formatDuration(555)).toBe('9 h 15')
	})
})
