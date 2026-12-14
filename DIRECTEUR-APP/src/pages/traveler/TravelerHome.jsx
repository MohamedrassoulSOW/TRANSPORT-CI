import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';
import { savePendingBooking } from './pendingBooking';

function formatPrice(value) {
  return `${Number(value || 0).toLocaleString('fr-FR')} F CFA`;
}

export default function TravelerHome() {
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [cities, setCities] = useState([]);
  const [trips, setTrips] = useState([]);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const from = params.get('from') || '';
  const to = params.get('to') || '';
  const date = params.get('date') || '';

  useEffect(() => {
    fetch(resolveApiMobileUrl('cities.php'))
      .then((response) => response.json())
      .then((payload) => setCities(Array.isArray(payload?.data) ? payload.data : []))
      .catch(() => setCities([]));
  }, []);

  useEffect(() => {
    if ((from && !to) || (!from && to)) {
      setTrips([]);
      return undefined;
    }

    const controller = new AbortController();
    const query = new URLSearchParams();
    if (from && to) {
      query.set('from', from);
      query.set('to', to);
    }
    if (date) query.set('date', date);
    setLoading(true);
    setError('');

    fetch(`${resolveApiMobileUrl('search_trips.php')}?${query.toString()}`, { signal: controller.signal })
      .then(async (response) => {
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success) {
          throw new Error(payload?.message || 'Aucun trajet trouvé.');
        }
        setTrips(Array.isArray(payload.trips) ? payload.trips : []);
      })
      .catch((exception) => {
        if (exception.name !== 'AbortError') {
          setTrips([]);
          setError(exception.message || 'La recherche a échoué.');
        }
      })
      .finally(() => setLoading(false));

    return () => controller.abort();
  }, [from, to, date]);

  const chooseTrip = (event, trip) => {
    const user = tokenManager.getUser();
    if (tokenManager.getToken() && user?.role === 'client') return;
    event.preventDefault();
    savePendingBooking({
      tripId: String(trip.id),
      label: `${trip.departure_city} → ${trip.arrival_city}`,
    });
    navigate('/voyageur/connexion');
  };

  const search = (event) => {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const next = new URLSearchParams();
    next.set('from', String(form.get('from') || ''));
    next.set('to', String(form.get('to') || ''));
    const chosenDate = String(form.get('date') || '');
    if (chosenDate) next.set('date', chosenDate);
    setParams(next);
  };

    const searching = Boolean(from && to);

    return (
    <section className="traveler-hero">
      <p className="traveler-muted">Réservation de billet</p>
      <h1>Réservez votre billet</h1>
      <p>Choisissez un départ, un siège, puis payez. Un compte simple permet seulement de réserver.</p>

      <form className="traveler-search" onSubmit={search} key={`${from}|${to}|${date}`}>
        <label className="traveler-field">
          <span>Départ</span>
          <input name="from" list="traveler-cities" defaultValue={from} required placeholder="Abidjan" />
        </label>
        <label className="traveler-field">
          <span>Arrivée</span>
          <input name="to" list="traveler-cities" defaultValue={to} required placeholder="Bouaké" />
        </label>
        <label className="traveler-field">
          <span>Date</span>
          <input name="date" type="date" defaultValue={date} />
        </label>
        <button className="traveler-button" type="submit">Rechercher</button>
        <datalist id="traveler-cities">
          {cities.map((city) => <option key={city} value={city} />)}
        </datalist>
      </form>

      {error && <div className="traveler-alert" role="alert">{error}</div>}
      {loading && <p className="traveler-muted">Recherche en cours…</p>}

      <div className="traveler-results">
        <h2 className="traveler-section-title">{searching ? 'Départs trouvés' : 'Prochains départs'}</h2>
        {trips.map((trip) => (
          <article className="traveler-card" key={trip.id}>
            <div>
              <h2>{trip.departure_city} → {trip.arrival_city}</h2>
              <p className="traveler-muted">
                {trip.company_name} · {trip.departure_date} · {trip.departure_time}
                {trip.arrival_time ? ` – ${trip.arrival_time}` : ''} · {trip.available_seats} places
              </p>
            </div>
            <div>
              <div className="traveler-price">{formatPrice(trip.price)}</div>
              <Link className="traveler-button" to={`/voyageur/reserver/${trip.id}`} onClick={(event) => chooseTrip(event, trip)}>Choisir</Link>
            </div>
          </article>
        ))}
        {!loading && trips.length === 0 && !error && (
          <p className="traveler-muted">Aucun départ publié pour le moment.</p>
        )}
      </div>
    </section>
  );
}
