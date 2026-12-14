import Head from 'next/head';
import type { GetServerSideProps } from 'next';
import DashboardClient from '../src/NextDashboardClient';

type DashboardStats = {
  gross_revenue?: number | string;
  reservations_today?: number | string;
  trips_published?: number | string;
  available_seats?: number | string;
};

type DashboardPageProps = {
  route: string;
  title: string;
  dashboardStats: DashboardStats | null;
  dashboardUnavailable: boolean;
  hasSession: boolean;
};

const dashboardStatKeys: (keyof DashboardStats)[] = [
  'gross_revenue',
  'reservations_today',
  'trips_published',
  'available_seats',
];

function isDashboardStats(value: unknown): value is DashboardStats {
  return typeof value === 'object'
    && value !== null
    && dashboardStatKeys.every((key) => {
      const stat = (value as Record<string, unknown>)[key];
      return stat === undefined || typeof stat === 'number' || typeof stat === 'string';
    });
}

const pageTitles: Record<string, string> = {
  '': 'Réserver un billet',
  voyageur: 'Réserver un billet',
  login: 'Connexion compagnie',
  connexion: 'Connexion compagnie',
  proprietaire: 'Espace compagnie',
  'admin-ville': 'Administration de ville',
  'chef-gare': 'Espace chef de gare',
  register: 'Inscrire une compagnie',
  inscription: 'Inscrire une compagnie',
  verify: 'Vérification de la compagnie',
  'auth/verify': 'Vérification de la compagnie',
  setup: 'Configuration de la compagnie',
  'onboarding/start': 'Configuration de la compagnie',
  'onboarding/setup': 'Configuration de la compagnie',
  'reset-password': 'Définir votre mot de passe',
};

function getDashboardApiUrl() {
  const configured = process.env.NEXT_PUBLIC_API_URL || process.env.VITE_API_URL;
  const base = configured || 'http://localhost/TransportCI/public/index.php?url=';

  if (base.includes('?url=')) return `${base}api/company/dashboard`;
  return `${base.replace(/\/+$/, '')}/api/company/dashboard`;
}

export const getServerSideProps: GetServerSideProps<DashboardPageProps> = async ({ req, resolvedUrl }) => {
  const route = resolvedUrl.split('?')[0].replace(/^\/|\/$/g, '');
  const token = req.cookies.transportci_ssr_token || '';
  let dashboardStats: DashboardStats | null = null;
  let dashboardUnavailable = false;

  if (token && ['proprietaire', 'admin-ville', 'chef-gare'].includes(route)) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);

    try {
      const response = await fetch(getDashboardApiUrl(), {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
        cache: 'no-store',
        signal: controller.signal,
      });

      if (response.ok) {
        const payload: unknown = await response.json();
        if (isDashboardStats(payload)) {
          dashboardStats = payload;
        } else {
          dashboardUnavailable = true;
          console.error('Dashboard SSR API returned an invalid response.');
        }
      } else if (response.status !== 401 && response.status !== 403 && response.status !== 404) {
        dashboardUnavailable = true;
        console.error(`Dashboard SSR API returned HTTP ${response.status}.`);
      }
    } catch (error) {
      dashboardUnavailable = true;
      console.error('Dashboard SSR API request failed:', error);
    } finally {
      clearTimeout(timeout);
    }
  }

  return {
    props: {
      route,
      title: pageTitles[route] || 'Espace TransportCI',
      dashboardStats,
      dashboardUnavailable,
      hasSession: Boolean(token),
    },
  };
};

function formatCurrency(value: number | string | undefined) {
  return `${new Intl.NumberFormat('fr-FR').format(Number(value) || 0)} FCFA`;
}

export default function DashboardPage({ route, title, dashboardStats, dashboardUnavailable, hasSession }: DashboardPageProps) {
  const isTravelerPage = route === '' || route === 'voyageur' || route.startsWith('voyageur/') || route === 'cgu' || route === 'confidentialite';
  const isPublicFlow = isTravelerPage || ['login', 'connexion', 'register', 'inscription', 'verify', 'auth/verify', 'setup', 'onboarding/start', 'onboarding/setup', 'reset-password'].includes(route);

  return (
    <>
      <Head>
        <title>{`TransportCI | ${title}`}</title>
      </Head>
      <main className={`next-dashboard-shell${isPublicFlow ? ' next-dashboard-login-shell' : ''}`}>
        {!isPublicFlow && (
          <>
            <section>
              {dashboardStats ? (
                <>
                  <p className="next-dashboard-caption">Indicateurs chargés côté serveur depuis l’API TransportCI.</p>
                  <dl className="next-dashboard-metrics">
                    <div><dt>Chiffre d’affaires</dt><dd>{formatCurrency(dashboardStats.gross_revenue)}</dd></div>
                    <div><dt>Réservations aujourd’hui</dt><dd>{Number(dashboardStats.reservations_today) || 0}</dd></div>
                    <div><dt>Trajets publiés</dt><dd>{Number(dashboardStats.trips_published) || 0}</dd></div>
                    <div><dt>Places disponibles</dt><dd>{Number(dashboardStats.available_seats) || 0}</dd></div>
                  </dl>
                </>
              ) : dashboardUnavailable ? (
                <p className="next-dashboard-caption" role="status">
                  Les indicateurs sont momentanément indisponibles ; le tableau de bord interactif reste accessible.
                </p>
              ) : hasSession ? (
                <p className="next-dashboard-caption">Chargement de votre espace sécurisé…</p>
              ) : (
                <p className="next-dashboard-caption">Connectez-vous pour consulter les indicateurs de votre espace.</p>
              )}
            </section>
          </>
        )}
        <DashboardClient />
      </main>
    </>
  );
}
