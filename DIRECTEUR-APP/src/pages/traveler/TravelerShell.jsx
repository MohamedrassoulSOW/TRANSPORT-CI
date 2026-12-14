import { Link, Outlet, useNavigate } from 'react-router-dom';
import { tokenManager } from '../../services/api';

export default function TravelerShell() {
  const navigate = useNavigate();
  const user = tokenManager.getUser();
  const isClient = user?.role === 'client';

  const logout = async () => {
    await tokenManager.clearSsrSession();
    ['transportci_token', 'transportci_auth_token', 'transportci_user', 'transportci_auth_user'].forEach((key) => {
      localStorage.removeItem(key);
    });
    navigate('/voyageur/connexion', { replace: true });
  };

  return (
    <div className="traveler-app">
      <header className="traveler-header">
        <Link to="/" className="traveler-brand">
          <img src="/transportci-logo.svg" alt="" />
          <span>Transport CI</span>
        </Link>
        <nav className="traveler-nav">
          <Link to="/">Réserver</Link>
          {isClient ? (
            <>
              <Link to="/voyageur/billets">Mes billets</Link>
              <button type="button" onClick={logout}>Déconnexion</button>
            </>
          ) : (
            <>
              <Link to="/voyageur/connexion">Connexion</Link>
              <Link to="/voyageur/inscription" className="traveler-nav-primary">Créer un compte</Link>
            </>
          )}
        </nav>
      </header>
      <main className="traveler-main">
        <Outlet />
      </main>
      <footer className="traveler-footer">
        <Link to="/cgu">Conditions d’utilisation</Link>
        <Link to="/confidentialite">Confidentialité</Link>
        {!isClient && <Link to="/login">Espace compagnie</Link>}
      </footer>
    </div>
  );
}
