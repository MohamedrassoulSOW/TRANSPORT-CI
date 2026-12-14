import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';
import { clearPendingBooking, readPendingBooking, savePendingBooking } from './pendingBooking';

export default function TravelerBook() {
  const { tripId } = useParams();
  const navigate = useNavigate();
  const user = tokenManager.getUser();
  const saved = readPendingBooking();
  const sameTrip = saved && String(saved.tripId) === String(tripId);
  const [trip, setTrip] = useState(null);
  const [seat, setSeat] = useState(sameTrip ? (saved.seat || '') : '');
  const [passengerName, setPassengerName] = useState(sameTrip ? (saved.passenger_name || user?.nom || '') : (user?.nom || ''));
  const [passengerPhone, setPassengerPhone] = useState(sameTrip ? (saved.passenger_phone || user?.phone || '') : (user?.phone || ''));
  const [passengerEmail, setPassengerEmail] = useState(sameTrip ? (saved.passenger_email || user?.email || '') : (user?.email || ''));
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const resumed = useRef(false);

  useEffect(() => {
    fetch(`${resolveApiMobileUrl('trip_seats.php')}?trip_id=${encodeURIComponent(tripId || '')}`)
      .then(async (response) => {
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success) {
          throw new Error(payload?.message || 'Trajet introuvable.');
        }
        setTrip(payload.data);
      })
      .catch((exception) => setError(exception.message));
  }, [tripId]);

  const remember = (resumeCheckout = false) => {
    savePendingBooking({
      tripId: String(tripId),
      seat,
      passenger_name: passengerName,
      passenger_phone: passengerPhone,
      passenger_email: passengerEmail,
      label: trip ? `${trip.departure_city} → ${trip.arrival_city}` : (saved?.label || ''),
      resumeCheckout,
    });
  };

  const startCheckout = async (details) => {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(resolveApiMobileUrl('client_checkout.php'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Authorization: `Bearer ${tokenManager.getToken()}`,
        },
        body: JSON.stringify({
          trip_id: Number(tripId),
          seat_number: details.seat,
          passenger_name: details.passenger_name,
          passenger_phone: details.passenger_phone,
          passenger_email: details.passenger_email,
        }),
      });
      const payload = await response.json().catch(() => null);
      if (!response.ok || !payload?.success || !payload.data?.checkout_url) {
        throw new Error(payload?.message || 'Le paiement n’a pas pu démarrer.');
      }
      clearPendingBooking();
      window.location.assign(payload.data.checkout_url);
    } catch (exception) {
      setError(exception.message || 'Le paiement n’a pas pu démarrer.');
      setLoading(false);
    }
  };

  const pay = async (event) => {
    event.preventDefault();
    if (!tokenManager.getToken() || user?.role !== 'client') {
      remember(true);
      navigate('/voyageur/connexion');
      return;
    }
    await startCheckout({
      seat,
      passenger_name: passengerName,
      passenger_phone: passengerPhone,
      passenger_email: passengerEmail,
    });
  };

  useEffect(() => {
    if (!trip || resumed.current || !sameTrip || !saved?.resumeCheckout || !seat) return undefined;
    if (!tokenManager.getToken() || tokenManager.getUser()?.role !== 'client') return undefined;
    resumed.current = true;
    savePendingBooking({ ...saved, resumeCheckout: false });
    startCheckout({
      seat,
      passenger_name: passengerName,
      passenger_phone: passengerPhone,
      passenger_email: passengerEmail,
    });
    return undefined;
  }, [trip]);

  if (!trip) {
    return <p className="traveler-muted">{error || 'Chargement du trajet…'}</p>;
  }

  const taken = new Set(trip.taken_seats || []);
  const seats = Array.from({ length: Math.max(trip.total_seats || 0, 0) }, (_, index) => String(index + 1));

  return (
    <section>
      <p className="traveler-muted">{trip.company_name}</p>
      <h1>{trip.departure_city} → {trip.arrival_city}</h1>
      <p className="traveler-muted">
        {trip.departure_date} · {trip.departure_time} · {Number(trip.price).toLocaleString('fr-FR')} F CFA
      </p>
      {!user || user.role !== 'client' ? (
        <div className="traveler-alert">
          <Link to="/voyageur/connexion" onClick={() => remember(false)}>Connectez-vous</Link> ou <Link to="/voyageur/inscription" onClick={() => remember(false)}>créez un compte</Link> pour continuer. Le trajet reste enregistré.
        </div>
      ) : null}
      {error && <div className="traveler-alert" role="alert">{error}</div>}
      <form className="traveler-form" onSubmit={pay}>
        <div>
          <strong>Siège</strong>
          <div className="traveler-seats">
            {seats.map((number) => (
              <button
                key={number}
                type="button"
                className="traveler-seat"
                disabled={taken.has(number)}
                aria-pressed={seat === number}
                onClick={() => setSeat(number)}
              >
                {number}
              </button>
            ))}
          </div>
        </div>
        <label className="traveler-field">
          <span>Nom du passager</span>
          <input name="passenger_name" required value={passengerName} onChange={(event) => setPassengerName(event.target.value)} />
        </label>
        <label className="traveler-field">
          <span>Téléphone du passager</span>
          <input name="passenger_phone" required value={passengerPhone} onChange={(event) => setPassengerPhone(event.target.value)} />
        </label>
        <label className="traveler-field">
          <span>Adresse mail du billet</span>
          <input name="passenger_email" type="email" required value={passengerEmail} onChange={(event) => setPassengerEmail(event.target.value)} placeholder="vous@mail.com" />
        </label>
        <button className="traveler-button" type="submit" disabled={loading || seat === ''}>
          {loading ? 'Ouverture de GeniusPay…' : 'Payer avec GeniusPay'}
        </button>
      </form>
    </section>
  );
}
