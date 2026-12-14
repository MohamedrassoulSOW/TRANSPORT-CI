import { ReactNode, useSyncExternalStore } from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import type { AuthSession, AuthUser } from './types/auth';
import SuperAdminDashboard from './pages/DG.jsx';
import OwnerDashboard from './pages/OwnerDashboard.jsx';
import CityAdminDashboard from './pages/CityAdminDashboard.jsx';
import StationManagerDashboard from './pages/StationManagerDashboard.jsx';
import VerifyCompany from './pages/VerifyCompany.jsx';
import RegisterCompany from './pages/RegisterCompany.jsx';
import LoginCompany from './pages/LoginCompany.jsx';
import OnboardingStart from './pages/OnboardingStart.jsx';
import CompanySetup from './pages/CompanySetup.jsx';
import PasswordSetup from './pages/PasswordSetup.jsx';
import TravelerShell from './pages/traveler/TravelerShell.jsx';
import TravelerHome from './pages/traveler/TravelerHome.jsx';
import TravelerAuth from './pages/traveler/TravelerAuth.jsx';
import TravelerBook from './pages/traveler/TravelerBook.jsx';
import TravelerTickets from './pages/traveler/TravelerTickets.jsx';
import TravelerPayment from './pages/traveler/TravelerPayment.jsx';
import LegalPage from './pages/traveler/LegalPage.jsx';
import TravelerVerifyEmail from './pages/traveler/TravelerVerifyEmail.jsx';

function isAuthUser(value: unknown): value is AuthUser {
  return typeof value === 'object'
    && value !== null
    && 'role' in value
    && typeof value.role === 'string';
}

function parseAuthUser(rawUser: string | null): AuthUser | null {
  if (!rawUser) return null;
  const parsed: unknown = JSON.parse(rawUser);
  return isAuthUser(parsed) ? parsed : null;
}

function getStoredSession(): AuthSession {
  if (typeof window === 'undefined') return { token: null, user: null };

  try {
    const previewSession = sessionStorage.getItem('transportci_preview_session');
    if (previewSession) {
      const parsedPreview: unknown = JSON.parse(previewSession);
      if (
        typeof parsedPreview === 'object'
        && parsedPreview !== null
        && 'token' in parsedPreview
        && typeof parsedPreview.token === 'string'
        && 'user' in parsedPreview
        && isAuthUser(parsedPreview.user)
      ) {
        return { token: parsedPreview.token, user: parsedPreview.user };
      }
    }

    const rawUser = localStorage.getItem('transportci_auth_user') || localStorage.getItem('transportci_user');
    const token = localStorage.getItem('transportci_token') || localStorage.getItem('transportci_auth_token');
    return { token, user: parseAuthUser(rawUser) };
  } catch {
    return { token: null, user: null };
  }
}

const authStorageKeys = [
  'transportci_token',
  'transportci_auth_token',
  'transportci_user',
  'transportci_auth_user',
];

function subscribeToAuthStorage(onChange: () => void) {
  if (typeof window === 'undefined') return () => {};

  const handleStorage = (event: StorageEvent) => {
    if (event.key === null || authStorageKeys.includes(event.key)) onChange();
  };
  window.addEventListener('storage', handleStorage);
  return () => window.removeEventListener('storage', handleStorage);
}

function getAuthStorageVersion() {
  if (typeof window === 'undefined') return '';
  return authStorageKeys.map((key) => localStorage.getItem(key) || '').join('|');
}

function useStoredAuthSession() {
  useSyncExternalStore(subscribeToAuthStorage, getAuthStorageVersion, () => '');
  return getStoredSession();
}

function ProtectedRoute({ children, allowedRoles = [] }: { children: ReactNode; allowedRoles?: string[] }) {
  const { token, user } = useStoredAuthSession();

  if (!token || !user) {
    return <Navigate to="/login" replace />;
  }

  if (allowedRoles.length > 0 && !allowedRoles.includes(user.role)) {
    return <Navigate to={getRoleHomePath(user)} replace />;
  }

  return children;
}

function hasOwnerAccess(user: AuthUser | null) {
  if (!user) return false;

  const role = user.role;
  if (role === 'admin_ville' || role === 'chef_gare') return false;
  const companyName = user.company_name || user.companyName || user.company || null;
  const membershipRole = user.membership_role || user.company_role || user.role_hint || null;

  if (['assistant', 'owner', 'admin'].includes(role)) return true;
  if (membershipRole === 'owner') return true;
  if (companyName && role === 'agent') return true;

  return false;
}

function getRoleHomePath(user: AuthUser | null) {
  if (user?.role === 'client') return '/voyageur';
  if (user?.role === 'admin_ville') return '/admin-ville';
  if (user?.role === 'chef_gare') return '/chef-gare';
  if (user?.role === 'assistant') return '/';
  if (hasOwnerAccess(user)) return '/proprietaire';
  return '/login';
}

function OwnerRoute() {
  const { token, user } = useStoredAuthSession();

  if (!token || !user) return <Navigate to="/login" replace />;
  if (user.role === 'admin_ville') return <Navigate to="/admin-ville" replace />;
  if (user.role === 'chef_gare') return <Navigate to="/chef-gare" replace />;
  if (hasOwnerAccess(user)) return <OwnerDashboard />;
  if (user.role === 'client') return <Navigate to="/voyageur" replace />;
  return <Navigate to="/login" replace />;
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        {/* Verification & Onboarding Flow */}
        <Route path="/verify" element={<VerifyCompany />} />
        <Route path="/auth/verify" element={<VerifyCompany />} />
        <Route path="/register" element={<RegisterCompany />} />
        <Route path="/inscription" element={<RegisterCompany />} />
        <Route path="/login" element={<LoginCompany />} />
        <Route path="/connexion" element={<LoginCompany />} />
        <Route path="/onboarding/start" element={<OnboardingStart />} />
        <Route path="/onboarding/setup" element={<CompanySetup />} />
        <Route path="/setup" element={<CompanySetup />} />
        <Route path="/reset-password" element={<PasswordSetup />} />

        {/* Core Dashboards */}
        <Route element={<TravelerShell />}>
          <Route path="/" element={<TravelerHome />} />
          <Route path="/voyageur" element={<TravelerHome />} />
          <Route path="/voyageur/connexion" element={<TravelerAuth mode="login" />} />
          <Route path="/voyageur/inscription" element={<TravelerAuth mode="register" />} />
          <Route path="/voyageur/reserver/:tripId" element={<TravelerBook />} />
          <Route path="/voyageur/billets" element={<TravelerTickets />} />
          <Route path="/voyageur/paiement" element={<TravelerPayment />} />
          <Route path="/voyageur/verifier-email" element={<TravelerVerifyEmail />} />
          <Route path="/cgu" element={<LegalPage kind="terms" />} />
          <Route path="/confidentialite" element={<LegalPage kind="privacy" />} />
        </Route>
        <Route path="/entreprises" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/utilisateurs" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/trajets-reservations" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/commissions" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/rapports" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/parametres" element={<ProtectedRoute allowedRoles={['assistant']}><SuperAdminDashboard /></ProtectedRoute>} />
        <Route path="/proprietaire" element={<OwnerRoute />} />
        <Route path="/admin-ville" element={<ProtectedRoute allowedRoles={['admin_ville', 'assistant']}><CityAdminDashboard /></ProtectedRoute>} />
        <Route path="/chef-gare" element={<ProtectedRoute allowedRoles={['chef_gare']}><StationManagerDashboard /></ProtectedRoute>} />
        <Route path="*" element={<Navigate to="/voyageur" replace />} />
      </Routes>
    </BrowserRouter>
  );
}