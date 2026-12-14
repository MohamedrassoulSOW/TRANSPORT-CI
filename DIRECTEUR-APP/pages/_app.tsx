import type { AppProps } from 'next/app';
import { ErrorBoundary } from '../src/components/ErrorBoundary';
import '../src/index.css';
import '../src/App.css';
import '../src/pages/CityAdminDashboard.css';
import '../src/pages/DG.css';
import '../src/pages/OwnerDashboard.css';
import '../src/pages/PasswordSetup.css';
import '../src/pages/StationManagerDashboard.css';
import 'leaflet/dist/leaflet.css';
import '../src/components/OwnerSalesMap.css';
import '../src/responsive.css';
import '../src/pages/traveler/traveler.css';

export default function AppShell({ Component, pageProps }: AppProps) {
  return (
    <ErrorBoundary>
      <Component {...pageProps} />
    </ErrorBoundary>
  );
}
