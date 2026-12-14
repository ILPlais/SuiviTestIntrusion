/**
 * Équipe d'un test (engagement-9) : présentation des empreintes de clés pour la
 * vérification hors bande (11.11, Points de vigilance).
 */
import { describe, expect, it } from 'vitest'
import { groupFingerprint } from '../../src/api/testMembers'

describe('groupFingerprint', () => {
	it('découpe une empreinte v6 en groupes de quatre caractères majuscules', () => {
		const fingerprint = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90'

		expect(groupFingerprint(fingerprint)).toBe('A1B2 C3D4 E5F6 0718 293A 4B5C 6D7E 8F90 A1B2 C3D4 E5F6 0718 293A 4B5C 6D7E 8F90')
	})

	it('garde un dernier groupe incomplet', () => {
		expect(groupFingerprint('abcdef')).toBe('ABCD EF')
	})

	it('rend une chaîne vide pour une empreinte vide', () => {
		expect(groupFingerprint('')).toBe('')
	})
})
