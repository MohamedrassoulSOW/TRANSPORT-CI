import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';
import { pendingBookingPath, readPendingBooking } from './pendingBooking';

export default function TravelerAuth({ mode }) {
  const navigate = useNavigate();
  const isRegister = mode === 'register';
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const pending = readPendingBooking();

  const submit = async (event) => {
    event.preventDefault();
    setError('');
    setLoading(true);
    const form = new FormData(event.currentTarget);
    const identifier = String(form.get('identifier') || '').trim();

    try {
      const response = await fetch(resolveApiMobileUrl(isRegister ? 'register.php' : 'login.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(isRegister
          ? {
            nom_complet: String(form.get('name') || ''),
            identifier,
            password: String(form.get('password') || ''),
          }
          : {
            identifier,
            password: String(form.get('password') || ''),
          }),
      });
      const payload = await response.json().catch(() => null);
      if (payload?.verification_required) {
        navigate(`/voyageur/verifier-email?email=${encodeURIComponent(payload.email || identifier)}`, { replace: true });
        return;
      }
      if (!response.ok || !payload?.success || !payload.token) {
        throw new Error(payload?.message || 'La connexion a échoué.');
      }
      if (!isRegister && payload.user?.role && payload.user.role !== 'client') {
        throw new Error('Ce compte appartient à un espace compagnie. Utilisez la connexion partenaire.');
      }
      await tokenManager.setToken(payload.token);
      tokenManager.setUser(payload.user);
      navigate(pendingBookingPath(), { replace: true });
    } catch (exception) {
      setError(exception.message || 'Impossible de contacter le serveur.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <section className="traveler-auth">
      <h1>{isRegister ? 'Créer un compte' : 'Connexion'}</h1>
      <p className="traveler-muted">
        {pending
          ? `Le trajet ${pending.label || 'choisi'} est enregistré. La réservation s’ouvre juste après.`
          : (isRegister
            ? 'Un nom, un numéro ou une adresse mail, et un mot de passe suffisent pour réserver.'
            : 'Connectez-vous avec le numéro ou l’adresse mail utilisés à l’inscription.')}
      </p>
      {error && <div className="traveler-alert" role="alert">{error}</div>}
      <form className="traveler-form" onSubmit={submit}>
        {isRegister && (
          <label className="traveler-field">
            <span>Nom complet</span>
            <input name="name" autoComplete="name" required placeholder="Awa Koné" />
          </label>
        )}
        <label className="traveler-field">
          <span>Numéro ou adresse mail</span>
          <input name="identifier" autoComplete="username" required placeholder="07 00 00 00 00 ou nom@mail.com" />
        </label>
        <label className="traveler-field">
          <span>Mot de passe</span>
          <input name="password" type="password" autoComplete={isRegister ? 'new-password' : 'current-password'} required minLength={6} />
        </label>
        <button className="traveler-button" type="submit" disabled={loading}>
          {loading ? 'Patientez…' : (isRegister ? 'Créer mon compte' : 'Se connecter')}
        </button>
      </form>
      <p className="traveler-muted" style={{ marginTop: 16 }}>
        {isRegister ? (
          <>Déjà inscrit ? <Link to="/voyageur/connexion">Se connecter</Link></>
        ) : (
          <>Pas encore de compte ? <Link to="/voyageur/inscription">Créer un compte</Link></>
        )}
      </p>
    </section>
  );
}
