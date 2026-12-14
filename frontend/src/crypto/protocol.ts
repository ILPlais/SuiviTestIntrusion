/**
 * Messages échangés avec le Worker crypto (13.04) : partagés par le Worker et
 * le fil principal, pour que chaque opération ait des entrées et des sorties
 * typées. Aucune sortie ne contient de clé privée déchiffrée ni de mot de passe.
 */
import type { EncryptedEvidence, EvidenceToDecrypt, EvidenceToShare, Recipient, SharedEntry } from './evidence'
import type { VaultCopies } from './vault'

/** Valeur de `schema_crypto` des preuves chiffrées par le Worker (13.01). */
export const SCHEMA_CRYPTO = 'openpgp-v6/seipd2-aes256-gcm'

/** Motifs d'échec traduits par l'interface. */
export type CryptoErrorReason =
	| 'out_of_memory'
	| 'failed'
	| 'unsupported'
	| 'wrong_secret'
	| 's2k_too_costly'
	| 's2k_unsupported'
	| 'fingerprint_mismatch'
	| 'locked'
	| 'no_recipient'
	| 'upload_failed'
	| 'integrity'
	| 'no_key'
	| 'download_failed'

/** Contexte du sel de `auth` (13.03). */
interface AccountContext {
	instanceId: string
	email: string
}

/** Entrées et sorties de chaque opération du Worker. */
export interface CryptoOperations {
	auth: {
		input: AccountContext & { password: string }
		output: { auth: string }
	}
	enroll: {
		input: AccountContext & { password: string }
		output: { auth: string, recoveryKey: string, vault: VaultCopies }
	}
	unlock: {
		input: { passwordCopy: string, password: string }
		output: { fingerprint: string, outdated: boolean }
	}
	rotate: {
		input: AccountContext & { passwordCopy: string, oldPassword: string, newPassword: string }
		output: { currentAuth: string, auth: string, passwordCopy: string, fingerprint: string }
	}
	recover: {
		input: AccountContext & { recoveryCopy: string, recoveryKey: string, newPassword: string }
		output: { auth: string, recoveryKey: string, vault: VaultCopies }
	}
	status: {
		input: Record<string, never>
		output: { unlocked: boolean, fingerprint: string | null }
	}
	/**
	 * Chiffrement d'une preuve (ged-chiffree-3) : le blob sort par parties sur
	 * `port` (voir PartMessage), le trousseau et le hash en résultat.
	 */
	encryptEvidence: {
		input: { file: Blob, recipients: Recipient[], port: MessagePort }
		output: EncryptedEvidence
	}
	/**
	 * Déchiffrement d'une preuve (ged-chiffree-4), dans le Worker de session :
	 * le Worker lit le blob à `url` (même origine), en vérifie le hash et ne
	 * rend le clair qu'intact, typé `type`.
	 */
	decryptEvidence: {
		input: { url: string, expected: EvidenceToDecrypt, type: string }
		output: { file: Blob }
	}
	/**
	 * Partage de CEK (ged-chiffree-5), dans le Worker de session : les CEK du
	 * détenteur sont chiffrées pour le bénéficiaire, sans quitter le Worker.
	 */
	shareKeys: {
		input: { documents: EvidenceToShare[], beneficiary: Recipient }
		output: { entries: SharedEntry[] }
	}
}

/**
 * Messages du canal des parties d'une preuve chiffrée : le Worker envoie
 * `{ part }` (ArrayBuffer transféré) et attend `{ ack: true }` avant de
 * produire la suivante, ou `{ ack: false }` pour abandonner.
 */
export type PartMessage = { part: ArrayBuffer } | { ack: boolean }
