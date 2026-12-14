import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';

export default function TravelerVerifyEmail() {
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const token = params.get('token') || '';
  const initialEmail = params.get('email') || '';
  const [email, setEmail] = useState(initialEmail);
  const [message, setMessage] = useState(token ? 'Confirmation du compte…' : 'Ouvrez le mail de confirmation pour activer le compte.');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!token) return undefined;
    let stopped = false;

    fetch(resolveApiMobileUrl('confirm_email.php'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ token }),
    })
      .then(async (response) => {
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success || !payload.token) {
          throw new Error(payload?.message || 'Le lien de confirmation est invalide.');
        }
        await tokenManager.setToken(payload.token);
        tokenManager.setUser(payload.user);
        if (!stopped) navigate('/voyageur', { replace: true });
      })
      .catch((exception) => {
        if (!stopped) setError(exception.message);
      });

    return () => {
      stopped = true;
    };
  }, [navigate, token]);

  const resend = async (event) => {
    event.preventDefault();
    setLoading(true);
    setError('');
    setMessage('');
    try {
      const response = await fetch(resolveApiMobileUrl('resend_account_email.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email }),
      });
      const payload = await response.json().catch(() => null);
      if (!response.ok || !payload?.success) {
        throw new Error(payload?.message || 'Impossible d’envoyer le mail.');
      }
      setMessage(payload.message);
    } catch (exception) {
      setError(exception.message);
    } finally {
      setLoading(false);
    }
  };

  return (
    <section className="traveler-auth">
      <h1>Confirmez votre mail</h1>
      {message && <p>{message}</p>}
      {error && <div className="traveler-alert" role="alert">{error}</div>}
      {!token && (
        <form className="traveler-form" onSubmit={resend}>
          <label className="traveler-field">
            <span>Adresse mail</span>
            <input type="email" value={email} onChange={(event) => setEmail(event.target.value)} required />
          </label>
          <button className="traveler-button" type="submit" disabled={loading}>
            {loading ? 'Envoi…' : 'Renvoyer le mail'}
          </button>
        </form>
      )}
      <p className="traveler-muted" style={{ marginTop: 16 }}>
        <Link to="/voyageur/connexion">Retour à la connexion</Link>
      </p>
    </section>
  );
}
