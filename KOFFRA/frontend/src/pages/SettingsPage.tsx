import { Fingerprint, KeyRound, Lock, MonitorSmartphone, RefreshCcw, ScrollText, ShieldAlert, ShieldCheck, Smartphone, Timer, UserCog } from 'lucide-react'
import { useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { z } from 'zod'
import { NavLink, Outlet } from 'react-router'
import { useFeedback } from '../components/feedback'
import { errorMessage } from '../components/format'
import { Badge, Button, CopyButton, Modal, PasswordInput, SelectField, TextInput } from '../components/ui'
import { qrSvgPath } from '../components/qr'
import { newPasswordSchema, rules, validate, type FieldErrors } from '../components/validation'
import { changePassword, prepareLogin, publicKeyFingerprint, regenerateRecoveryKey, wipe } from '../crypto'
import { useReauth } from '../app/reauth'
import { useSession } from '../app/session'
import { koffra, toApiPassword, toApiRecovery } from '../services/api/koffra'
import { rotateVaultKey } from '../features/vault/operations'
import { DemoDataSection } from '../features/vault/DemoData'
import { RecoveryKeyNotice, StrengthMeter } from './auth/AuthLayout'

const totpSchema = z.object({ code: rules.otp })

const TABS = [
  { to: 'compte', label: 'Mon compte', icon: UserCog, admin: false },
  { to: 'appareils', label: 'Appareils', icon: MonitorSmartphone, admin: false },
  { to: 'journal', label: 'Journal d’audit', icon: ScrollText, admin: true },
]

/** Écran Paramètres : un seul endroit, organisé en onglets. */
export function SettingsLayout() {
  const { isAdmin } = useSession()
  return (
    <div className="page settings">
      <header className="settings-head">
        <h1>Paramètres</h1>
        <nav className="tabs" aria-label="Rubriques des paramètres">
          {TABS.filter((t) => isAdmin || !t.admin).map(({ to, label, icon: Icon }) => (
            <NavLink key={to} to={to} className={({ isActive }) => `tab-link ${isActive ? 'active' : ''}`}>
              <Icon className="icon" aria-hidden />
              <span>{label}</span>
            </NavLink>
          ))}
        </nav>
      </header>
      <div className="settings-body">
        <Outlet />
      </div>
    </div>
  )
}

function Section({ icon: Icon, title, description, children }: { icon: typeof Lock; title: string; description?: ReactNode; children: ReactNode }) {
  return (
    <section className="card settings-section">
      <header>
        <span className="section-icon" aria-hidden>
          <Icon />
        </span>
        <div>
          <h2>{title}</h2>
          {description ? <p className="muted">{description}</p> : null}
        </div>
      </header>
      <div className="stack">{children}</div>
    </section>
  )
}

/** Onglet « Mon compte » : mot de passe, clé de récupération, empreinte, verrouillage. */
export function AccountSettings() {
  const { me, account, isAdmin, autoLockMinutes, setAutoLockMinutes, refresh } = useSession()
  const { withReauth } = useReauth()
  const { toast, confirm } = useFeedback()
  const [fingerprint, setFingerprint] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [newRecovery, setNewRecovery] = useState<string | null>(null)

  useEffect(() => {
    if (me) void publicKeyFingerprint(me.keys.public_key).then(setFingerprint)
  }, [me])

  const run = async (name: string, fn: () => Promise<void>) => {
    setBusy(name)
    try {
      await fn()
      return true
    } catch (err) {
      toast('error', errorMessage(err))
      return false
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="settings-grid">
      <div className="stack-lg">
      <PasswordChange
        busy={busy === 'password'}
        onSubmit={(current, next) =>
          run('password', async () => {
            if (!account || !me) return
            const { authKey, wrapKey } = await prepareLogin(current, me.keys.kdf_params)
            await wipe(wrapKey)
            await koffra.reauth(authKey)
            const material = await changePassword(account, next, { ops: me.keys.kdf_params.ops, mem: me.keys.kdf_params.mem })
            await koffra.changePassword(toApiPassword(material))
            await refresh()
            toast('success', 'Mot de passe modifié. Vos autres sessions ont été fermées.')
          })
        }
      />
      {isAdmin ? <VaultTools /> : null}
      </div>

      <div className="stack-lg">
        <TwoFactorSection />

        <Section icon={Timer} title="Verrouillage automatique" description="Le coffre se verrouille aussi à la fermeture de l’onglet.">
          <SelectField label="Verrouiller après" value={autoLockMinutes} onChange={(e) => setAutoLockMinutes(Number(e.target.value))}>
            {[1, 2, 5, 10, 15, 30].map((m) => (
              <option key={m} value={m}>
                {m} minute{m > 1 ? 's' : ''} d’inactivité
              </option>
            ))}
          </SelectField>
        </Section>

        <Section icon={KeyRound} title="Clé de récupération" description="Si vous avez perdu l’ancienne ou pensez qu’elle a été vue. L’ancienne cessera de fonctionner.">
          <div>
            <Button
              variant="secondary"
              icon={RefreshCcw}
              busy={busy === 'recovery'}
              onClick={async () => {
                if (!(await confirm({ title: 'Remplacer la clé de récupération ?', message: 'L’ancienne clé ne fonctionnera plus.', confirmLabel: 'Générer une nouvelle clé', tone: 'warning' }))) return
                await run('recovery', async () => {
                  if (!account) return
                  const { recovery, recoveryKey } = await regenerateRecoveryKey(account)
                  await withReauth(() => koffra.regenerateRecovery(toApiRecovery(recovery)))
                  setNewRecovery(recoveryKey)
                })
              }}
            >
              Générer une nouvelle clé
            </Button>
          </div>
        </Section>

        <Section icon={Fingerprint} title="Mon empreinte de sécurité" description="À communiquer à un administrateur qui vous transmet l’accès.">
          <p className="fingerprint">{fingerprint}</p>
        </Section>
      </div>

      <div className="span-all">
        <Section icon={ShieldAlert} title="Limites de sécurité">
          <ul className="bullets">
            <li>KOFFRA n’est ni inviolable ni certifié : un appareil compromis ou laissé déverrouillé peut exposer vos données.</li>
            <li>Ne stockez jamais de code PIN, CVV, mot de passe de paiement ni code OTP bancaire.</li>
            <li>Sans mot de passe ni clé de récupération, les données sont définitivement perdues.</li>
          </ul>
        </Section>
      </div>

      {newRecovery ? (
        <Modal icon={KeyRound} title="Nouvelle clé de récupération" onClose={() => setNewRecovery(null)} size="lg">
          <RecoveryKeyNotice recoveryKey={newRecovery} onDone={() => setNewRecovery(null)} />
        </Modal>
      ) : null}
    </div>
  )
}

/** Double authentification par application (Google Authenticator, Microsoft Authenticator, 2FAS…). */
function TwoFactorSection() {
  const { me, refresh } = useSession()
  const { withReauth } = useReauth()
  const { toast } = useFeedback()
  const [setup, setSetup] = useState<{ secret: string; uri: string } | null>(null)
  const [disabling, setDisabling] = useState(false)
  const [code, setCode] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const enabled = me?.user.totp_enabled ?? false

  const close = () => {
    setSetup(null)
    setDisabling(false)
    setCode('')
    setError(null)
  }

  async function start() {
    setBusy(true)
    try {
      setSetup(await withReauth(() => koffra.totpSetup()))
    } catch (err) {
      toast('error', errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault()
    const invalid = validate(totpSchema, { code })
    if (invalid) return setError(invalid.code ?? 'Code invalide.')
    setBusy(true)
    setError(null)
    try {
      if (disabling) await withReauth(() => koffra.totpDisable(code))
      else await koffra.totpEnable(code)
      await refresh()
      toast('success', disabling ? 'Double authentification désactivée.' : 'Double authentification activée : le code de l’application sera demandé à chaque connexion.')
      close()
    } catch (err) {
      setError(errorMessage(err))
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  const qr = setup ? qrSvgPath(setup.uri) : null

  return (
    <Section
      icon={ShieldCheck}
      title="Double authentification"
      description="En plus du mot de passe, un code à 6 chiffres de votre téléphone est demandé à chaque connexion."
    >
      <div className="row between">
        {enabled ? <Badge tone="green">Activée</Badge> : <Badge tone="amber">Désactivée</Badge>}
        {enabled ? (
          <Button variant="secondary" size="sm" onClick={() => setDisabling(true)}>
            Désactiver
          </Button>
        ) : (
          <Button icon={Smartphone} size="sm" busy={busy && !setup} onClick={() => void start()}>
            Activer
          </Button>
        )}
      </div>

      {setup || disabling ? (
        <Modal icon={ShieldCheck} title={disabling ? 'Désactiver la double authentification' : 'Activer la double authentification'} onClose={close} size={disabling ? 'sm' : 'md'}>
          <form onSubmit={submit} className="stack" noValidate>
            {setup && qr ? (
              <>
                <ol className="bullets">
                  <li>Installez une application d’authentification (Google Authenticator, Microsoft Authenticator, 2FAS…).</li>
                  <li>Scannez ce QR code avec l’application.</li>
                  <li>Saisissez le code à 6 chiffres qu’elle affiche.</li>
                </ol>
                <svg className="totp-qr" viewBox={`0 0 ${qr.size} ${qr.size}`} role="img" aria-label="QR code à scanner" shapeRendering="crispEdges">
                  <rect width={qr.size} height={qr.size} fill="#fff" />
                  <path d={qr.path} fill="#000" />
                </svg>
                <div className="totp-secret">
                  <span className="muted small">Impossible de scanner ? Saisissez cette clé :</span>
                  <code>{setup.secret.match(/.{1,4}/g)?.join(' ')}</code>
                  <CopyButton value={setup.secret} label="Copier la clé" />
                </div>
              </>
            ) : (
              <p className="muted">Saisissez le code actuel de votre application. Votre mot de passe vous sera aussi demandé.</p>
            )}
            <TextInput
              label="Code de l’application"
              icon={Smartphone}
              inputMode="numeric"
              maxLength={6}
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
              error={error}
              autoComplete="one-time-code"
              autoFocus
              className="otp-input"
              required
            />
            <Button type="submit" busy={busy} className="btn-block" variant={disabling ? 'danger' : 'primary'}>
              {disabling ? 'Désactiver' : 'Activer'}
            </Button>
          </form>
        </Modal>
      ) : null}
    </Section>
  )
}

/** Outils du coffre (onglet « Mon compte ») : données de test et rotation de la clé du coffre. */
function VaultTools() {
  const { account, vaultKeys, currentKey, refresh } = useSession()
  const { withReauth } = useReauth()
  const { toast, confirm } = useFeedback()
  const [busy, setBusy] = useState<string | null>(null)
  const [progress, setProgress] = useState('')

  const run = async (name: string, fn: () => Promise<void>) => {
    setBusy(name)
    try {
      await fn()
    } catch (err) {
      toast('error', errorMessage(err))
    } finally {
      setBusy(null)
      setProgress('')
    }
  }

  return (
    <>
      <DemoDataSection />
      <Section icon={RefreshCcw} title="Rotation de la clé du coffre" description="Recommandée après la désactivation d’un administrateur : toutes les données sont re-chiffrées avec une nouvelle clé.">
        {progress && busy === 'rotation' ? (
          <div className="progress" role="status">
            Re-chiffrement : {progress}
          </div>
        ) : null}
        <div>
          <Button
            variant="secondary"
            icon={RefreshCcw}
            busy={busy === 'rotation'}
            disabled={!currentKey}
            onClick={async () => {
              if (
                !(await confirm({
                  title: 'Re-chiffrer tout le coffre ?',
                  message: 'Une nouvelle clé sera créée et toutes les entrées re-chiffrées. Ne fermez pas la page pendant l’opération.',
                  confirmLabel: 'Lancer la rotation',
                  tone: 'warning',
                }))
              )
                return
              await run('rotation', async () => {
                if (!account || !currentKey) return
                const admins = await koffra.admins()
                const version = await withReauth(() => rotateVaultKey(account, vaultKeys, currentKey.version, admins.data, (d, t) => setProgress(`${d}/${t}`)))
                await refresh()
                toast('success', `Rotation terminée : clé du coffre version ${version}.`)
              })
            }}
          >
            Lancer la rotation
          </Button>
        </div>
      </Section>
    </>
  )
}

const passwordChangeSchema = newPasswordSchema({ current: rules.currentPassword })

function PasswordChange({ busy, onSubmit }: { busy: boolean; onSubmit: (current: string, next: string) => Promise<boolean> }) {
  const [values, setValues] = useState({ current: '', password: '', confirm: '' })
  const [errors, setErrors] = useState<FieldErrors<typeof values>>({})
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }))

  async function submit(e: FormEvent) {
    e.preventDefault()
    const invalid = validate(passwordChangeSchema, values)
    setErrors(invalid ?? {})
    if (invalid) return
    if (await onSubmit(values.current, values.password)) setValues({ current: '', password: '', confirm: '' })
  }

  return (
    <Section icon={Lock} title="Changer de mot de passe" description="Vos données ne sont pas re-chiffrées : seule l’enveloppe de votre clé change.">
      <form className="stack" onSubmit={submit} noValidate>
        <PasswordInput label="Mot de passe actuel" value={values.current} onChange={set('current')} error={errors.current} autoComplete="current-password" required />
        <PasswordInput label="Nouveau mot de passe" value={values.password} onChange={set('password')} error={errors.password} autoComplete="new-password" required />
        <StrengthMeter password={values.password} />
        <PasswordInput label="Confirmer le nouveau mot de passe" value={values.confirm} onChange={set('confirm')} error={errors.confirm} autoComplete="new-password" required />
        <div>
          <Button type="submit" busy={busy}>
            Changer le mot de passe
          </Button>
        </div>
      </form>
    </Section>
  )
}

