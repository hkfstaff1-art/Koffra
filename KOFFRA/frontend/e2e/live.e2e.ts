/**
 * Test de bout en bout RÉEL : module crypto + client API du frontend contre l'API Laravel lancée.
 * Prérequis : base vierge, `php artisan serve`, MAIL_MAILER=log (mail-dev.log).
 * Lancement : voir infra/scripts/e2e.sh (variables KOFFRA_E2E_URL, KOFFRA_E2E_TOKEN, KOFFRA_E2E_MAILLOG).
 */
import { readFileSync } from 'node:fs'
import { beforeAll, describe, expect, it } from 'vitest'
import {
  createAccountKeys,
  decryptFile,
  decryptItem,
  encryptFile,
  encryptItem,
  generateVaultKey,
  MIN_KDF_COST,
  openSealedSpaceKey,
  openSealedVaultKey,
  prepareLogin,
  publicKeyFingerprint,
  sealVaultKeyFor,
  sha256Hex,
  unlockAccount,
  unwrapSpaceKey,
  unwrapVaultKey,
  wrapSpaceKey,
  wrapVaultKey,
  type Envelope,
  type UnlockedAccount,
  type VaultKey,
} from '../src/crypto'
import { koffra, toApiAccountMaterial, type MeResponse } from '../src/services/api/koffra'
import { activateCollaboratorSpace, rotateVaultKey } from '../src/features/vault/operations'

const BASE = process.env.KOFFRA_E2E_URL ?? 'http://127.0.0.1:8000'
const TOKEN = process.env.KOFFRA_E2E_TOKEN ?? ''
const MAILLOG = process.env.KOFFRA_E2E_MAILLOG ?? ''

// --- Navigateur simulé : un « pot à cookies » par utilisateur -----------------
type Jar = Map<string, string>
const jars: Record<string, Jar> = { owner: new Map(), invitee: new Map(), collab: new Map() }
let current: Jar = jars.owner!
const use = (name: 'owner' | 'invitee' | 'collab') => {
  current = jars[name]!
  syncDocumentCookie()
}
function syncDocumentCookie() {
  ;(globalThis as { document?: { cookie: string } }).document = { cookie: current.has('XSRF-TOKEN') ? `XSRF-TOKEN=${current.get('XSRF-TOKEN')}` : '' }
}

const realFetch = globalThis.fetch
globalThis.fetch = (async (input: RequestInfo | URL, init: RequestInit = {}) => {
  const headers = new Headers(init.headers)
  headers.set('Cookie', [...current].map(([k, v]) => `${k}=${v}`).join('; '))
  headers.set('Referer', 'http://localhost:5173/')
  headers.set('Origin', 'http://localhost:5173')
  headers.set('Connection', 'close')
  const res = await realFetch(BASE + String(input), { ...init, headers })
  for (const c of res.headers.getSetCookie()) {
    const [pair] = c.split(';')
    const [k, ...v] = pair!.split('=')
    current.set(k!.trim(), v.join('='))
  }
  syncDocumentCookie()
  return res
}) as typeof fetch

const lastMail = (pattern: RegExp): string => {
  const matches = [...readFileSync(MAILLOG, 'utf8').matchAll(new RegExp(pattern, 'g'))]
  const value = matches.at(-1)?.[1]
  if (!value) throw new Error(`Email introuvable (${pattern})`)
  return value
}
const lastCode = () => lastMail(/code de vérification KOFFRA est : (\d{6})/)

async function unlockFrom(me: MeResponse, password: string): Promise<{ account: UnlockedAccount; keys: Map<number, VaultKey> }> {
  const { wrapKey } = await prepareLogin(password, me.keys.kdf_params)
  const account = await unlockAccount(wrapKey, {
    userUuid: me.user.uuid,
    encryptedUserKey: me.keys.encrypted_user_key,
    publicKey: me.keys.public_key,
    encryptedPrivateKey: me.keys.encrypted_private_key,
  })
  const keys = new Map<number, VaultKey>()
  for (const g of me.keys.vault_key_grants) {
    if (g.type === 'confirmed') keys.set(g.key_version, await unwrapVaultKey(account, g.encrypted_key as Envelope, g.key_version))
    else {
      const k = await openSealedVaultKey(account, g.encrypted_key as string, g.key_version)
      await koffra.confirmVault(g.key_version, await wrapVaultKey(account, k))
      keys.set(g.key_version, k)
    }
  }
  return { account, keys }
}

/** Clés d'espace : confirmées, ou reçues scellées puis confirmées (comme le fait la session). */
async function spaceKeysFrom(account: UnlockedAccount, me: MeResponse): Promise<Map<string, VaultKey>> {
  const keys = new Map<string, VaultKey>()
  for (const g of me.keys.space_grants) {
    if (g.type === 'confirmed') keys.set(g.space_uuid, await unwrapSpaceKey(account, g.encrypted_key as Envelope, g.space_uuid))
    else {
      const k = await openSealedSpaceKey(account, g.encrypted_key as string, g.space_uuid)
      await koffra.confirmSpace(g.space_uuid, await wrapSpaceKey(account, k))
      keys.set(g.space_uuid, k)
    }
  }
  return keys
}

/** Code TOTP (RFC 6238) calculé comme le ferait une application d'authentification. */
async function totpCode(secret: string, offsetSteps = 0): Promise<string> {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
  const bits = [...secret].map((c) => alphabet.indexOf(c).toString(2).padStart(5, '0')).join('')
  const key = new Uint8Array(Math.floor(bits.length / 8)).map((_, i) => parseInt(bits.slice(i * 8, i * 8 + 8), 2))
  const counter = new DataView(new ArrayBuffer(8))
  counter.setBigUint64(0, BigInt(Math.floor(Date.now() / 30_000) + offsetSteps))
  const hmacKey = await crypto.subtle.importKey('raw', key, { name: 'HMAC', hash: 'SHA-1' }, false, ['sign'])
  const h = new Uint8Array(await crypto.subtle.sign('HMAC', hmacKey, counter.buffer))
  const o = h[19]! & 0x0f
  const value = ((h[o]! & 0x7f) << 24) | (h[o + 1]! << 16) | (h[o + 2]! << 8) | h[o + 3]!
  return String(value % 1_000_000).padStart(6, '0')
}

const OWNER_PASSWORD = 'Propriétaire : phrase de passe e2e 2026 !'
const INVITEE_PASSWORD = 'Invité : autre phrase de passe e2e 2026 ?'
const COLLAB_PASSWORD = 'Collaborateur : sa phrase de passe e2e 2026 #'
const CLIENT_PHONE = '+225 07 00 00 00 42'
const collabItemUuid = crypto.randomUUID()
let spaceUuid = ''
const SECRET = 'Mot-de-passe-Bancaire-Ultra-Secret-987'
const itemUuid = crypto.randomUUID()
let owner: { account: UnlockedAccount; keys: Map<number, VaultKey> }
let ownerMe: MeResponse

describe('KOFFRA de bout en bout (API réelle + chiffrement réel)', () => {
  beforeAll(() => {
    if (!TOKEN || !MAILLOG) throw new Error('KOFFRA_E2E_TOKEN et KOFFRA_E2E_MAILLOG requis')
    use('owner')
  })

  it('installe le propriétaire : clés générées localement, code email, coffre v1', async () => {
    expect((await koffra.setupStatus()).installed).toBe(false)
    const start = await koffra.setupStart({ token: TOKEN, name: 'Propriétaire E2E', email: 'owner@koffra.test' })
    const created = await createAccountKeys(OWNER_PASSWORD, start.user_uuid, MIN_KDF_COST)
    const vk = await generateVaultKey(1)
    await koffra.setupComplete({ ...toApiAccountMaterial(created.material), vault_key: await wrapVaultKey(created.account, vk), code: lastCode(), device_label: 'E2E propriétaire' })

    ownerMe = await koffra.me()
    expect(ownerMe.user.email).toBe('owner@koffra.test')
    owner = await unlockFrom(ownerMe, OWNER_PASSWORD)
    expect(owner.keys.get(1)?.key).toEqual(vk.key)
  })

  it('enregistre une entrée chiffrée que le serveur ne peut pas lire', async () => {
    const key = owner.keys.get(1)!
    const data = { type: 'login', title: 'Banque E2E', fields: { username: 'compta', password: SECRET }, custom: [], notes: '', attachments: [] }
    await koffra.createItem({ uuid: itemUuid, space_uuid: null, key_version: 1, payload: await encryptItem(key, itemUuid, data), category_uuid: null, favorite: true })

    const items = await koffra.allItems()
    expect(JSON.stringify(items)).not.toContain(SECRET)
    expect(JSON.stringify(items)).not.toContain('Banque E2E')
    expect(await decryptItem(key, itemUuid, items[0]!.payload)).toEqual(data)
  })

  it('ajoute puis relit une pièce jointe chiffrée', async () => {
    const attUuid = crypto.randomUUID()
    const plain = new TextEncoder().encode('Contrat confidentiel E2E '.repeat(5000))
    const { fileKey, data } = await encryptFile(plain, attUuid)
    await koffra.uploadAttachment(itemUuid, attUuid, data, await sha256Hex(data))
    const downloaded = await koffra.downloadAttachment(attUuid)
    expect(new TextDecoder().decode(downloaded)).not.toContain('Contrat confidentiel')
    expect(await decryptFile(downloaded, fileKey, attUuid)).toEqual(plain)
  })

  it('invite un admin, vérifie son empreinte et lui transmet le coffre (sealed box)', async () => {
    const { authKey } = await prepareLogin(OWNER_PASSWORD, ownerMe.keys.kdf_params)
    await koffra.reauth(authKey)
    await koffra.invite('admin2@koffra.test')
    const token = lastMail(/invitation#([A-Za-z0-9_-]{43})/)

    use('invitee')
    const start = await koffra.invitationStart(token)
    const created = await createAccountKeys(INVITEE_PASSWORD, start.user_uuid, MIN_KDF_COST)
    await koffra.invitationAccept({ ...toApiAccountMaterial(created.material), name: 'Admin E2E', device_label: 'E2E invité' })
    const inviteeFingerprint = await publicKeyFingerprint(created.material.publicKey)
    await expect(koffra.allItems()).rejects.toMatchObject({ status: 403 }) // pas encore d'accès

    use('owner')
    const admin = (await koffra.admins()).data.find((a) => a.email === 'admin2@koffra.test')!
    expect(await publicKeyFingerprint(admin.public_key)).toBe(inviteeFingerprint) // comparaison « hors bande »
    await koffra.reauth(authKey)
    await koffra.grantVault(admin.uuid, 1, await sealVaultKeyFor(admin.public_key, owner.keys.get(1)!), [])

    use('invitee')
    const invitee = await unlockFrom(await koffra.me(), INVITEE_PASSWORD) // confirme l'accès scellé
    const items = await koffra.allItems()
    expect((await decryptItem(invitee.keys.get(1)!, itemUuid, items[0]!.payload)).fields).toMatchObject({ password: SECRET })
    expect((await koffra.me()).keys.vault_key_grants.map((g) => g.type)).toEqual(['confirmed'])
  })

  it('invite un collaborateur, active son espace : il ne voit que ses entrées, les admins voient tout', async () => {
    const { authKey } = await prepareLogin(OWNER_PASSWORD, ownerMe.keys.kdf_params)
    use('owner')
    await koffra.reauth(authKey)
    await koffra.invite('collab@koffra.test', 'collaborator')
    const token = lastMail(/invitation#([A-Za-z0-9_-]{43})/)

    use('collab')
    const start = await koffra.invitationStart(token)
    expect(start.role).toBe('collaborator')
    const created = await createAccountKeys(COLLAB_PASSWORD, start.user_uuid, MIN_KDF_COST)
    const accepted = await koffra.invitationAccept({ ...toApiAccountMaterial(created.material), name: 'Paul Collaborateur', device_label: 'E2E collaborateur' })
    expect(accepted.user.role).toBe('collaborator')
    await expect(koffra.allItems()).rejects.toMatchObject({ status: 403 }) // espace pas encore activé

    // L'admin vérifie l'empreinte puis active l'espace (clé générée dans SON navigateur)
    use('owner')
    const admins = (await koffra.admins()).data
    const collabInfo = admins.find((a) => a.email === 'collab@koffra.test')!
    expect(collabInfo.role).toBe('collaborator')
    expect(await publicKeyFingerprint(collabInfo.public_key)).toBe(await publicKeyFingerprint(created.material.publicKey))
    await koffra.reauth(authKey)
    const spaceKey = await activateCollaboratorSpace(owner.account, collabInfo, admins)
    spaceUuid = spaceKey.space!

    // Le collaborateur confirme sa clé et enregistre un contact dans son espace
    use('collab')
    const collabMe = await koffra.me()
    expect(collabMe.space_uuid).toBe(spaceUuid)
    expect(collabMe.keys.vault_key_grants).toEqual([])
    const collab = await unlockFrom(collabMe, COLLAB_PASSWORD)
    const collabKeys = await spaceKeysFrom(collab.account, collabMe)
    const mine = collabKeys.get(spaceUuid)!
    const data = { type: 'contact', title: 'Client Atlantique', fields: { phone: CLIENT_PHONE }, custom: [], notes: '', attachments: [] }
    await koffra.createItem({ uuid: collabItemUuid, space_uuid: spaceUuid, key_version: 1, payload: await encryptItem(mine, collabItemUuid, data), category_uuid: null, favorite: false })
    await expect(
      koffra.createItem({ uuid: crypto.randomUUID(), space_uuid: null, key_version: 1, payload: await encryptItem(mine, crypto.randomUUID(), data), category_uuid: null, favorite: false }),
    ).rejects.toMatchObject({ status: 403 })
    const seen = await koffra.allItems()
    expect(seen.map((i) => i.uuid)).toEqual([collabItemUuid]) // jamais le coffre commun
    expect(JSON.stringify(seen)).not.toContain(CLIENT_PHONE)
    await expect(koffra.admins()).rejects.toMatchObject({ status: 403 })
    await expect(koffra.activity()).rejects.toMatchObject({ status: 403 })

    // L'admin propriétaire lit et modifie l'entrée du collaborateur
    use('owner')
    const ownerSpaces = await spaceKeysFrom(owner.account, await koffra.me())
    const all = await koffra.allItems()
    expect(all.map((i) => i.uuid).sort()).toEqual([itemUuid, collabItemUuid].sort())
    const theirs = all.find((i) => i.uuid === collabItemUuid)!
    expect(((await decryptItem(ownerSpaces.get(spaceUuid)!, collabItemUuid, theirs.payload)).fields as Record<string, string>).phone).toBe(CLIENT_PHONE)
    const edited = { ...data, notes: 'Rappeler lundi (note de l’admin)' }
    await koffra.updateItem(collabItemUuid, { revision: theirs.revision, key_version: 1, payload: await encryptItem(ownerSpaces.get(spaceUuid)!, collabItemUuid, edited) })

    use('collab')
    const updated = (await koffra.allItems())[0]!
    expect((await decryptItem(mine, collabItemUuid, updated.payload)).notes).toBe('Rappeler lundi (note de l’admin)')

    // L'autre admin reçoit aussi la clé de l'espace (scellée à l'activation) et lit l'entrée
    use('invitee')
    const inviteeMe = await koffra.me()
    const invitee = await unlockFrom(inviteeMe, INVITEE_PASSWORD)
    const inviteeSpaces = await spaceKeysFrom(invitee.account, inviteeMe)
    const forInvitee = (await koffra.allItems()).find((i) => i.uuid === collabItemUuid)!
    expect(((await decryptItem(inviteeSpaces.get(spaceUuid)!, collabItemUuid, forInvitee.payload)).fields as Record<string, string>).phone).toBe(CLIENT_PHONE)
  })

  it('effectue la rotation de la clé : tout est re-chiffré et l’invité suit', async () => {
    use('owner')
    const { authKey } = await prepareLogin(OWNER_PASSWORD, ownerMe.keys.kdf_params)
    await koffra.reauth(authKey)
    const version = await rotateVaultKey(owner.account, owner.keys, 1, (await koffra.admins()).data)
    expect(version).toBe(2)
    expect((await koffra.vaultKeyStatus()).active_version).toBe(2)

    use('invitee')
    const invitee = await unlockFrom(await koffra.me(), INVITEE_PASSWORD)
    const item = (await koffra.allItems()).find((i) => i.uuid === itemUuid)!
    expect(item.key_version).toBe(2)
    expect(((await decryptItem(invitee.keys.get(2)!, itemUuid, item.payload)).fields as Record<string, string>).password).toBe(SECRET)
    // les espaces des collaborateurs gardent leur propre clé
    expect((await koffra.allItems()).find((i) => i.uuid === collabItemUuid)?.key_version).toBe(1)
  })

  it('double authentification : code de l’application exigé à chaque connexion, sans email', async () => {
    use('collab')
    let me = await koffra.me()
    const { authKey } = await prepareLogin(COLLAB_PASSWORD, me.keys.kdf_params)
    await koffra.reauth(authKey)
    const { secret, uri } = await koffra.totpSetup()
    expect(uri).toContain(`secret=${secret}`)
    await koffra.totpEnable(await totpCode(secret))
    expect((await koffra.me()).user.totp_enabled).toBe(true)

    await koffra.logout()
    const mailsBefore = readFileSync(MAILLOG, 'utf8').length
    const login = await koffra.login({ email: 'collab@koffra.test', auth_key: authKey, device_label: 'E2E collaborateur' })
    expect(login).toEqual({ totp_required: true })
    expect(readFileSync(MAILLOG, 'utf8').length).toBe(mailsBefore) // aucun code email
    await expect(koffra.me()).rejects.toMatchObject({ status: 401 })
    await expect(koffra.verifyTotp('000000')).rejects.toMatchObject({ code: 'totp_invalid' })

    // Le code de l'activation est déjà consommé : le suivant (pas de 30 s) est accepté, décalage toléré.
    const next = await totpCode(secret, 1)
    me = await koffra.verifyTotp(next)
    expect(me.user.totp_enabled).toBe(true)
    // Rejouer le même code sur une nouvelle tentative : refusé
    await koffra.logout()
    await koffra.login({ email: 'collab@koffra.test', auth_key: authKey, device_label: 'E2E collaborateur' })
    await expect(koffra.verifyTotp(next)).rejects.toMatchObject({ code: 'totp_invalid' })

    use('owner')
    expect((await koffra.admins()).data.find((a) => a.email === 'collab@koffra.test')?.totp_enabled).toBe(true)
  })

  it('consigne les actions au journal sans aucun secret', async () => {
    use('owner')
    const log = JSON.stringify((await koffra.activity()).data)
    expect(log).toContain('vault.rotation_completed')
    expect(log).toContain('space.created')
    expect(log).toContain('security.totp_enabled')
    expect(log).not.toContain(CLIENT_PHONE)
    expect(log).not.toContain(SECRET)
  })
})
