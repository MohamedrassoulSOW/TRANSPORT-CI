import React, { useState } from 'react';
import { useLocation, useNavigate, Link } from 'react-router-dom';
import { Mail, Lock, ArrowRight, Eye, EyeOff, CheckCircle2 } from 'lucide-react';
import { resolveApiMobileUrl, tokenManager } from '../services/api';

export default function LoginCompany() {
  const navigate = useNavigate();
  const location = useLocation();
  const invitee = location.state?.invitee || null;
  const inviteeName = [invitee?.first_name, invitee?.last_name].filter(Boolean).join(' ');
  const [identifier, setIdentifier] = useState(() => invitee?.email || '');
  const [password, setPassword] = useState('');
  const [loading, setLoading] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState('');

  const clearAuthState = async () => {
    const sessionKeys = [
      'transportci_token',
      'transportci_auth_token',
      'transportci_user',
      'transportci_auth_user',
      'company_name',
      'company_verified',
      'transportci_preview_session',
    ];

    sessionKeys.forEach((key) => {
      localStorage.removeItem(key);
      sessionStorage.removeItem(key);
    });
    await tokenManager.clearSsrSession();
  };

  const handleLogin = async (e) => {
    e.preventDefault();
    setError('');
    await clearAuthState();

    const cleanIdentifier = identifier.trim();
    const cleanPassword = password.trim();

    if (!cleanIdentifier || !cleanPassword) {
      setError('Veuillez renseigner votre email et votre mot de passe.');
      return;
    }

    setLoading(true);

    try {
      const response = await fetch(resolveApiMobileUrl('login.php'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
        },
        body: JSON.stringify({
          email: cleanIdentifier,
          password: cleanPassword,
        }),
      });

      const data = await response.json().catch(() => null);

      if (!response.ok || !data?.success) {
        throw new Error(data?.message || 'Identifiants ou mot de passe incorrects.');
      }

      const user = data.user || null;
      const token = data.token || null;

      if (token) {
        await tokenManager.setToken(token);
      }

      if (user) {
        tokenManager.setUser(user);
        if (user.company_name) {
          localStorage.setItem('company_name', user.company_name);
        }
      }

      const role = user?.role;

      if (role === 'client') {
        navigate('/voyageur', { replace: true });
        return;
      }
      if (role === 'admin_ville') {
        navigate('/admin-ville', { replace: true });
        return;
      }
      if (role === 'chef_gare') {
        navigate('/chef-gare', { replace: true });
        return;
      }
      if (['assistant', 'admin', 'owner'].includes(role)
        || (role === 'agent' && Boolean(user?.company_name || user?.companyName))) {
        navigate('/proprietaire', { replace: true });
        return;
      }

      await clearAuthState();
      setError('Ce compte ne dispose pas d’un espace web compagnie.');
    } catch (err) {
      setError(err.message || 'Impossible de contacter le serveur. Vérifiez votre connexion.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="company-login-page">
      <div className="company-login-layout">
        <aside className="company-login-intro">
          <Link to="/" className="company-login-brand" aria-label="Transport CI, accueil">
            <img src="/transportci-logo.svg" alt="" />
            <span>Transport CI</span>
          </Link>
          <p className="company-login-eyebrow">ESPACE PARTENAIRE</p>
          <h1>Votre compagnie, en mouvement.</h1>
          <p className="company-login-description">
            Retrouvez vos outils de gestion et pilotez votre activité TransportCI depuis un espace unique.
          </p>
          <ul className="company-login-benefits">
            <li><CheckCircle2 size={18} aria-hidden="true" /> Un accès sécurisé à votre espace</li>
            <li><CheckCircle2 size={18} aria-hidden="true" /> Vos opérations réunies au même endroit</li>
          </ul>
        </aside>

        <section className="company-login-card" aria-labelledby="company-login-title">
          <div className="company-login-card-heading">
            <span>ESPACE SÉCURISÉ</span>
            <h2 id="company-login-title">
              {inviteeName ? `Bienvenue, ${inviteeName}` : 'Connexion compagnie'}
            </h2>
            <p className="company-login-caption">
              {inviteeName
                ? `Votre compte est activé. Connectez-vous avec ${invitee.email} pour accéder à votre espace.`
                : 'Connectez-vous pour accéder à votre espace de gestion.'}
            </p>
          </div>

          {error && (
            <div className="company-login-error" role="alert">
              {error}
            </div>
          )}

          <form onSubmit={handleLogin} className="company-login-form">
            <div>
              <label htmlFor="company-login-identifier">Email ou téléphone (+225)</label>
              <div className="company-login-input-wrap">
                <Mail size={18} aria-hidden="true" />
                <input
                  id="company-login-identifier"
                  type="text"
                  autoComplete="username"
                  required
                  value={identifier}
                  onChange={(e) => setIdentifier(e.target.value)}
                  placeholder="nom@compagnie.ci ou 07 12 34 56 78"
                />
              </div>
            </div>

            <div>
              <div className="company-login-password-label">
                <label htmlFor="company-login-password">Mot de passe</label>
              </div>
              <div className="company-login-input-wrap">
                <Lock size={18} aria-hidden="true" />
                <input
                  id="company-login-password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="current-password"
                  required
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  placeholder="Votre mot de passe"
                />
                <button
                  type="button"
                  className="company-login-visibility"
                  onClick={() => setShowPassword((visible) => !visible)}
                  aria-label={showPassword ? 'Masquer le mot de passe' : 'Afficher le mot de passe'}
                  aria-pressed={showPassword}
                >
                  {showPassword ? <EyeOff size={19} /> : <Eye size={19} />}
                </button>
              </div>
            </div>

            <div className="company-login-submit-wrap">
              <button
                type="submit"
                disabled={loading}
                className="company-login-submit"
              >
                {loading ? 'Connexion...' : 'Se connecter'}
                {!loading && <ArrowRight size={18} aria-hidden="true" />}
              </button>
            </div>

            <div className="company-login-footer">
              <p>
                <span>Pas encore de compte ? </span>
                <Link to="/register">Inscrire une compagnie</Link>
                <span> · </span>
                <Link to="/voyageur">Réserver un billet</Link>
              </p>
              <Link to="/verify" className="company-login-verify">Vérifier un compte avec code SMS</Link>
            </div>
          </form>
        </section>
      </div>
    </div>
  );
}
