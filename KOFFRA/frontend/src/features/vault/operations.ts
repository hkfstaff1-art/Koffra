import {
  decryptCategoryName,
  encryptCategoryName,
  generateSpaceKey,
  generateVaultKey,
  reencryptItem,
  sealSpaceKeyFor,
  sealVaultKeyFor,
  wrapSpaceKey,
  wrapVaultKey,
  type UnlockedAccount,
  type VaultKey,
} from '../../crypto'
import { koffra, type AdminInfo } from '../../services/api/koffra'

/** Admins actifs (autres que moi) qui détiennent ou attendent la clé du coffre commun. */
function otherVaultAdmins(admins: AdminInfo[]): AdminInfo[] {
  return admins.filter((a) => !a.is_me && a.role === 'admin' && a.status === 'active' && a.vault_access !== 'none')
}

/**
 * Rotation de la clé du coffre commun (docs/09 §5.6) : nouvelle clé, enveloppes pour chaque admin ayant accès,
 * re-chiffrement des entrées et catégories du coffre commun, puis activation.
 * Les espaces des collaborateurs ont leur propre clé et ne sont pas concernés.
 */
export async function rotateVaultKey(
  account: UnlockedAccount,
  vaultKeys: ReadonlyMap<number, VaultKey>,
  currentVersion: number,
  admins: AdminInfo[],
  onProgress?: (done: number, total: number) => void,
): Promise<number> {
  const newKey = await generateVaultKey(currentVersion + 1)

  await koffra.startRotation({
    version: newKey.version,
    own_grant: await wrapVaultKey(account, newKey),
    sealed_grants: await Promise.all(otherVaultAdmins(admins).map(async (a) => ({ user_uuid: a.uuid, sealed_key: await sealVaultKeyFor(a.public_key, newKey) }))),
  })

  const items = (await koffra.allItems('with')).filter((i) => i.space_uuid === null && i.key_version < newKey.version)
  const categories = (await koffra.categories()).data.filter((c) => c.space_uuid === null && c.key_version < newKey.version)
  const total = items.length + categories.length
  let done = 0

  for (const item of items) {
    const old = vaultKeys.get(item.key_version)
    if (!old) throw new Error('Une entrée utilise une clé inconnue : rotation interrompue.')
    const payload = await reencryptItem(old, newKey, item.uuid, item.payload)
    await koffra.updateItem(item.uuid, { revision: item.revision, payload, key_version: newKey.version })
    onProgress?.(++done, total)
  }
  for (const c of categories) {
    const old = vaultKeys.get(c.key_version)
    if (!old) throw new Error('Une catégorie utilise une clé inconnue : rotation interrompue.')
    const name = await decryptCategoryName(old, c.uuid, c.name)
    await koffra.updateCategory(c.uuid, { key_version: newKey.version, name: await encryptCategoryName(newKey, c.uuid, name) })
    onProgress?.(++done, total)
  }

  await koffra.activateRotation(newKey.version)
  return newKey.version
}

/**
 * Donne l'accès à un nouvel admin : clé du coffre commun ET clé de chaque espace, scellées pour sa clé publique.
 * ⚠ L'empreinte de la clé publique doit avoir été vérifiée hors bande.
 */
export async function grantAdminAccess(target: AdminInfo, currentKey: VaultKey, spaceKeys: ReadonlyMap<string, VaultKey>): Promise<void> {
  const sealed = await sealVaultKeyFor(target.public_key, currentKey)
  const spaceGrants = await Promise.all([...spaceKeys.values()].map(async (k) => ({ space_uuid: k.space!, sealed_key: await sealSpaceKeyFor(target.public_key, k) })))
  await koffra.grantVault(target.uuid, currentKey.version, sealed, spaceGrants)
}

/**
 * Active l'espace d'un collaborateur : nouvelle clé d'espace, gardée par moi (userKey) et scellée pour
 * le collaborateur (empreinte vérifiée hors bande) et pour chaque autre admin du coffre.
 */
export async function activateCollaboratorSpace(account: UnlockedAccount, target: AdminInfo, admins: AdminInfo[]): Promise<VaultKey> {
  const spaceKey = await generateSpaceKey(crypto.randomUUID())
  const recipients = [target, ...otherVaultAdmins(admins)]
  await koffra.createSpace(target.uuid, {
    space_uuid: spaceKey.space!,
    own_grant: await wrapSpaceKey(account, spaceKey),
    sealed_grants: await Promise.all(recipients.map(async (a) => ({ user_uuid: a.uuid, sealed_key: await sealSpaceKeyFor(a.public_key, spaceKey) }))),
  })
  return spaceKey
}
