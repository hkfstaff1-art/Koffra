import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query'
import { useState, type ReactNode } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router'
import { FeedbackProvider } from '../components/feedback'
import { InstallPrompt } from '../components/InstallPrompt'
import { Spinner } from '../components/ui'
import { VaultProvider } from '../features/vault/VaultProvider'
import { ActivityPage } from '../pages/ActivityPage'
import { AdminsPage } from '../pages/AdminsPage'
import { DashboardPage } from '../pages/DashboardPage'
import { DevicesPage } from '../pages/DevicesPage'
import { AccountSettings, SettingsLayout } from '../pages/SettingsPage'
import { InstallPage } from '../pages/auth/InstallPage'
import { InvitationPage } from '../pages/auth/InvitationPage'
import { LoginPage, UnlockPage } from '../pages/auth/LoginPage'
import { RecoveryPage } from '../pages/auth/RecoveryPage'
import { ItemDetailPage } from '../pages/vault/ItemDetailPage'
import { ItemEditorPage } from '../pages/vault/ItemEditorPage'
import { VaultPage } from '../pages/vault/VaultPage'
import { koffra } from '../services/api/koffra'
import { AppLayout } from './AppLayout'
import { ReauthProvider } from './reauth'
import { SessionProvider, useSession } from './session'

function FullPageSpinner() {
  return (
    <div className="auth-shell">
      <Spinner label="Chargement de KOFFRA…" />
    </div>
  )
}

function PublicRoutes() {
  const status = useQuery({ queryKey: ['setup-status'], queryFn: koffra.setupStatus })
  if (status.isPending) return <FullPageSpinner />
  const installed = status.data?.installed ?? true

  return (
    <Routes>
      <Route path="/installation" element={installed ? <Navigate to="/connexion" replace /> : <InstallPage />} />
      <Route path="/invitation" element={<InvitationPage />} />
      <Route path="/recuperation" element={<RecoveryPage />} />
      <Route path="/connexion" element={<LoginPage />} />
      <Route path="*" element={<Navigate to="/connexion" replace />} />
    </Routes>
  )
}

function PrivateRoutes() {
  return (
    <ReauthProvider>
      <VaultProvider>
        <Routes>
          <Route element={<AppLayout />}>
            <Route index element={<DashboardPage />} />
            <Route path="coffre" element={<VaultPage />}>
              <Route path="nouveau" element={<ItemEditorPage />} />
              <Route path=":uuid" element={<ItemDetailPage />} />
              <Route path=":uuid/modifier" element={<ItemEditorPage />} />
            </Route>
            <Route path="parametres" element={<SettingsLayout />}>
              <Route index element={<Navigate to="compte" replace />} />
              <Route path="compte" element={<AccountSettings />} />
              <Route path="appareils" element={<DevicesPage />} />
              <Route path="administrateurs" element={<Navigate to="/administrateurs" replace />} />
              <Route path="journal" element={<AdminOnly><ActivityPage /></AdminOnly>} />
              <Route path="sauvegarde" element={<Navigate to="/parametres/compte" replace />} />
            </Route>
            <Route path="administrateurs" element={<AdminOnly><div className="page"><AdminsPage /></div></AdminOnly>} />
            <Route path="journal" element={<Navigate to="/parametres/journal" replace />} />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        </Routes>
      </VaultProvider>
    </ReauthProvider>
  )
}

/** Écrans réservés aux administrateurs (le serveur refuse de toute façon ces appels aux collaborateurs). */
function AdminOnly({ children }: { children: ReactNode }) {
  const { isAdmin } = useSession()
  return isAdmin ? children : <Navigate to="/" replace />
}

function Gate() {
  const { phase } = useSession()
  if (phase === 'loading') return <FullPageSpinner />
  if (phase === 'anonymous') return <PublicRoutes />
  if (phase === 'locked') return <UnlockPage />
  return <PrivateRoutes />
}

export function App() {
  // Cache TanStack Query en mémoire uniquement (jamais persisté sur disque).
  const [queryClient] = useState(() => new QueryClient({ defaultOptions: { queries: { refetchOnWindowFocus: false, retry: false } } }))

  return (
    <QueryClientProvider client={queryClient}>
      <BrowserRouter>
        <FeedbackProvider>
          <SessionProvider>
            <Gate />
            <InstallPrompt />
          </SessionProvider>
        </FeedbackProvider>
      </BrowserRouter>
    </QueryClientProvider>
  )
}
