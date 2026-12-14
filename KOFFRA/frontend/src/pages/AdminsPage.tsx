import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Fingerprint, FolderLock, KeyRound, Mail, ShieldCheck, Trash2, UserMinus, UserPlus, Users } from 'lucide-react'
import { useEffect, useState, type FormEvent } from 'react'
import { z } from 'zod'
import { useFeedback } from '../components/feedback'
import { errorMessage, formatDate } from '../components/format'
import { Alert, Badge, Button, Checkbox, IconButton, Modal, PageHeader, SelectField, Spinner, TextInput } from '../components/ui'
import { rules, validate } from '../components/validation'
import { publicKeyFingerprint } from '../crypto'
import { useReauth } from '../app/reauth'
import { useSession } from '../app/session'
import { activateCollaboratorSpace, grantAdminAccess } from '../features/vault/operations'
import { koffra, ROLE_LABELS, type AdminInfo, type Role } from '../services/api/koffra'

const inviteSchema = z.object({ email: rules.email })

function initials(name: string): string {
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((w) => w[0]?.toUpperCase() ?? '')
    .join('')
}

/**
 * Utilisateurs : administrateurs (tout le coffre, 5 max) et collaborateurs (leur seul espace, sans limite).
 * Les accès sont transmis après vérification hors bande de l'empreinte de sécurité.
 */
export function AdminsPage() {
  const { me, account, currentKey, spaceKeys, refresh } = useSession()
  const { withReauth } = useReauth()
  const { toast, confirm } = useFeedback()
  const qc = useQueryClient()
  const admins = useQuery({ queryKey: ['admins'], queryFn: koffra.admins })
  const invitations = useQuery({ queryKey: ['invitations'], queryFn: koffra.invitations })
  const [email, setEmail] = useState('')
  const [role, setRole] = useState<Role>('collaborator')
  const [emailError, setEmailError] = useState<string | null>(null)
  const [granting, setGranting] = useState<AdminInfo | null>(null)
  const [busy, setBusy] = useState(false)

  const run = async (fn: () => Promise<unknown>, ok: string, kind: 'success' | 'warning' = 'success') => {
    setBusy(true)
    try {
      await withReauth(fn)
      toast(kind, ok)
      await Promise.all([qc.invalidateQueries({ queryKey: ['admins'] }), qc.invalidateQueries({ queryKey: ['invitations'] }), refresh()])
      return true
    } catch (err) {
      toast('error', errorMessage(err))
      return false
    } finally {
      setBusy(false)
    }
  }

  function invite(e: FormEvent) {
    e.preventDefault()
    const invalid = validate(inviteSchema, { email })
    setEmailError(invalid?.email ?? null)
    if (invalid) return
    void run(() => koffra.invite(email, role), `Invitation envoyée à ${email}.`).then((ok) => ok && setEmail(''))
  }

  const seatsLeft = (me?.limits.max_accounts ?? 5) - (me?.limits.used_seats ?? 0)
  const adminFull = role === 'admin' && seatsLeft <= 0

  async function grant(target: AdminInfo) {
    if (!currentKey || !account) return
    const done =
      target.role === 'admin'
        ? await run(() => grantAdminAccess(target, currentKey, spaceKeys), `Accès transmis à ${target.name}.`)
        : await run(() => activateCollaboratorSpace(account, target, admins.data?.data ?? []), `Espace de ${target.name} activé.`)
    if (done) setGranting(null)
  }

  return (
    <div className="stack-lg">
      <PageHeader
        title="Utilisateurs"
        description={`${me?.limits.used_seats ?? 0} administrateur(s) sur ${me?.limits.max_accounts ?? 5}, invitations comprises · collaborateurs sans limite.`}
      />
      <Alert kind="info" title="Deux rôles">
        <strong>Administrateur</strong> : voit et gère tout le coffre, y compris les espaces des collaborateurs. <strong>Collaborateur</strong> : dispose de son
        propre espace et ne voit que ce qu’il y ajoute.
      </Alert>

      <section className="card stack">
        <h2>
          <Users className="icon" aria-hidden /> Comptes
        </h2>
        {admins.isPending ? <Spinner /> : null}
        <ul className="list">
          {admins.data?.data.map((a) => (
            <li key={a.uuid} className="list-row admin-row">
              <span className="avatar" aria-hidden>
                {initials(a.name)}
              </span>
              <div className="grow">
                <strong>
                  {a.name} {a.is_me ? <Badge tone="blue">Vous</Badge> : null} <Badge tone={a.role === 'admin' ? 'blue' : 'neutral'}>{ROLE_LABELS[a.role]}</Badge>{a.totp_enabled ? <> <Badge tone="green">2FA</Badge></> : null}
                </strong>
                <small className="muted">
                  {a.email} · dernière connexion : {formatDate(a.last_login_at)}
                </small>
              </div>
              {a.status === 'disabled' ? (
                <Badge tone="red">Désactivé</Badge>
              ) : a.vault_access === 'confirmed' ? (
                <Badge tone="green">Accès actif</Badge>
              ) : a.vault_access === 'pending_confirmation' ? (
                <Badge tone="amber">Accès transmis</Badge>
              ) : (
                <Badge tone="neutral">Sans accès</Badge>
              )}
              {!a.is_me && a.status === 'active' && a.vault_access === 'none' && currentKey ? (
                <Button size="sm" icon={a.role === 'admin' ? KeyRound : FolderLock} onClick={() => setGranting(a)}>
                  {a.role === 'admin' ? 'Donner l’accès' : 'Activer son espace'}
                </Button>
              ) : null}
              {!a.is_me && a.status === 'active' ? (
                <IconButton
                  icon={UserMinus}
                  label={`Désactiver ${a.name}`}
                  className="danger-hover"
                  onClick={async () => {
                    const isAdmin = a.role === 'admin'
                    if (
                      await confirm({
                        title: `Désactiver ${a.name} ?`,
                        message: isAdmin
                          ? 'Ses sessions seront fermées immédiatement et son accès au coffre retiré. Une rotation de la clé du coffre sera ensuite recommandée.'
                          : 'Ses sessions seront fermées immédiatement. Ses entrées restent visibles par les administrateurs.',
                        confirmLabel: 'Désactiver',
                        tone: 'danger',
                        icon: UserMinus,
                      })
                    ) {
                      await run(
                        () => koffra.disableAdmin(a.uuid),
                        isAdmin ? 'Compte désactivé. Recommandé : rotation de la clé du coffre (Paramètres).' : 'Compte désactivé.',
                        isAdmin ? 'warning' : 'success',
                      )
                    }
                  }}
                />
              ) : null}
            </li>
          ))}
        </ul>
      </section>

      <section className="card stack">
        <h2>
          <UserPlus className="icon" aria-hidden /> Inviter un utilisateur
        </h2>
        <form onSubmit={invite} className="inline-form" noValidate>
          <TextInput label="Adresse email" icon={Mail} type="email" value={email} onChange={(e) => setEmail(e.target.value)} error={emailError} />
          <SelectField label="Rôle" value={role} onChange={(e) => setRole(e.target.value as Role)}>
            <option value="collaborator">Collaborateur — son propre espace</option>
            <option value="admin">Administrateur — tout le coffre</option>
          </SelectField>
          <Button type="submit" icon={UserPlus} busy={busy} disabled={adminFull}>
            Inviter
          </Button>
        </form>
        {adminFull ? (
          <Alert kind="warning">Nombre maximal d’administrateurs atteint. Vous pouvez toujours inviter des collaborateurs.</Alert>
        ) : (
          <p className="muted small">L’invité reçoit un lien valable 72 heures.</p>
        )}
        {invitations.data?.data.length ? (
          <ul className="list">
            {invitations.data.data.map((i) => (
              <li key={i.uuid} className="list-row">
                <Mail className="icon muted" aria-hidden />
                <span className="grow">
                  {i.email} <Badge tone="neutral">{ROLE_LABELS[i.role] ?? i.role}</Badge> <small className="muted">— expire le {formatDate(i.expires_at)}</small>
                </span>
                <IconButton
                  icon={Trash2}
                  label={`Annuler l’invitation de ${i.email}`}
                  className="danger-hover"
                  onClick={async () => {
                    if (await confirm({ title: 'Annuler l’invitation ?', message: `Le lien envoyé à ${i.email} ne fonctionnera plus.`, confirmLabel: 'Annuler l’invitation', tone: 'danger' })) {
                      await run(() => koffra.revokeInvitation(i.uuid), 'Invitation annulée.')
                    }
                  }}
                />
              </li>
            ))}
          </ul>
        ) : null}
      </section>

      {granting && currentKey ? <GrantModal user={granting} onClose={() => setGranting(null)} onConfirm={() => grant(granting)} /> : null}
    </div>
  )
}

/** Vérification hors bande de l'empreinte de la clé publique avant de sceller une clé. */
function GrantModal({ user, onClose, onConfirm }: { user: AdminInfo; onClose: () => void; onConfirm: () => Promise<void> }) {
  const [fingerprint, setFingerprint] = useState('')
  const [checked, setChecked] = useState(false)
  const [busy, setBusy] = useState(false)
  const isAdmin = user.role === 'admin'
  useEffect(() => {
    void publicKeyFingerprint(user.public_key).then(setFingerprint)
  }, [user.public_key])

  return (
    <Modal
      icon={Fingerprint}
      title={isAdmin ? `Donner l’accès au coffre à ${user.name}` : `Activer l’espace de ${user.name}`}
      description="Vérifiez l’empreinte de sécurité par téléphone ou en personne avant de transmettre l’accès."
      onClose={onClose}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Annuler
          </Button>
          <Button
            icon={ShieldCheck}
            disabled={!checked}
            busy={busy}
            onClick={async () => {
              setBusy(true)
              await onConfirm()
              setBusy(false)
            }}
          >
            {isAdmin ? 'Transmettre l’accès' : 'Activer l’espace'}
          </Button>
        </>
      }
    >
      <div className="stack">
        <p>
          Demandez à <strong>{user.name}</strong> de lire l’empreinte affichée sur son écran. Elle doit être <strong>identique</strong> :
        </p>
        <p className="fingerprint">{fingerprint}</p>
        {isAdmin ? null : (
          <p className="muted small">Un espace personnel chiffré sera créé. {user.name} n’y verra que ses propres entrées ; les administrateurs y auront aussi accès.</p>
        )}
        <Alert kind="warning">Si elle diffère, n’accordez pas l’accès : quelqu’un pourrait intercepter les données.</Alert>
        <Checkbox checked={checked} onChange={(e) => setChecked(e.target.checked)} label="J’ai vérifié l’empreinte par un autre canal (téléphone, en personne)." />
      </div>
    </Modal>
  )
}
