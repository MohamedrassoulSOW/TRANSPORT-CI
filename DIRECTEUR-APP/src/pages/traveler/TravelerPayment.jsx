import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';

const labels = {
  pending: 'Paiement en cours de confirmation',
  paid: 'Paiement confirmé. Votre billet est enregistré.',
  failed: 'Le paiement n’a pas abouti. Le siège a été libéré.',
};

export default function TravelerPayment() {
  const [params] = useSearchParams();
  const reference = params.get('ref') || '';
  const [state, setState] = useState('pending');
  const [message, setMessage] = useState('Nous vérifions le paiement auprès de GeniusPay.');

  useEffect(() => {
    const token = tokenManager.getToken();
    if (!reference || !token) {
      setState('failed');
      setMessage('Connectez-vous pour retrouver cette réservation.');
      return undefined;
    }

    let stopped = false;
    let attempts = 0;

    const readStatus = async () => {
      const response = await fetch(`${resolveApiMobileUrl('payment_status.php')}?ref=${encodeURIComponent(reference)}`, {
        headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
      });
      const payload = await response.json().catch(() => null);
      if (!response.ok || !payload?.success) {
        throw new Error(payload?.message || 'Statut indisponible.');
      }
      if (!stopped) {
        setState(payload.data.state || 'pending');
        setMessage(labels[payload.data.state] || labels.pending);
      }
      return payload.data.state;
    };

    const timer = window.setInterval(async () => {
      attempts += 1;
      try {
        const next = await readStatus();
        if (next === 'paid' || next === 'failed' || attempts > 8) {
          window.clearInterval(timer);
        }
      } catch (exception) {
        if (!stopped) setMessage(exception.message);
      }
    }, 4000);

    readStatus().catch((exception) => {
      if (!stopped) setMessage(exception.message);
    });

    return () => {
      stopped = true;
      window.clearInterval(timer);
    };
  }, [reference]);

  return (
    <section className="traveler-auth">
      <h1>Paiement</h1>
      <p>{message}</p>
      {reference && <p className="traveler-muted">Référence {reference}</p>}
      <Link className="traveler-button" to="/voyageur/billets">Voir mes billets</Link>
    </section>
  );
}
