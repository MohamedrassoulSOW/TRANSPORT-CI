import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import QRCode from 'qrcode';
import { resolveApiMobileUrl, tokenManager } from '../../services/api';

const STATUS_LABELS = {
  pending: 'En attente de paiement',
  confirmed: 'Confirmé',
  paid: 'Payé',
  cancelled: 'Annulé',
  used: 'Utilisé',
  valide: 'Valide',
};

function formatDate(value) {
  if (!value) return '';
  const date = new Date(`${value}T12:00:00`);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleDateString('fr-FR', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });
}

function formatPrice(value) {
  return `${Number(value || 0).toLocaleString('fr-FR')} F CFA`;
}

function wrapText(context, text, x, y, maxWidth, lineHeight) {
  const words = String(text || '—').split(' ');
  let line = '';
  let top = y;
  const paint = (value) => {
    context.fillText(value, x, top);
    top += lineHeight;
  };
  words.forEach((word) => {
    if (context.measureText(word).width > maxWidth) {
      if (line) paint(line);
      line = '';
      let chunk = '';
      [...word].forEach((character) => {
        const next = chunk + character;
        if (context.measureText(next).width > maxWidth && chunk) {
          paint(chunk);
          chunk = character;
        } else {
          chunk = next;
        }
      });
      line = chunk;
      return;
    }
    const next = line ? `${line} ${word}` : word;
    if (context.measureText(next).width > maxWidth && line) {
      paint(line);
      line = word;
    } else {
      line = next;
    }
  });
  if (line) paint(line);
  return top;
}

async function downloadTicket(booking) {
  const trip = booking.trip || {};
  const qrValue = booking.ticket?.qr_payload || booking.reservation_code;
  const qrUrl = await QRCode.toDataURL(qrValue, { margin: 1, width: 280, errorCorrectionLevel: 'M' });
  const canvas = document.createElement('canvas');
  canvas.width = 1100;
  canvas.height = 640;
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.strokeStyle = '#e4e7e2';
  context.strokeRect(16, 16, canvas.width - 32, canvas.height - 32);

  context.fillStyle = '#5d6b73';
  context.font = '600 22px sans-serif';
  context.fillText(trip.company_name || 'Compagnie', 48, 72);
  context.fillStyle = '#1d2932';
  context.font = '700 36px sans-serif';
  context.fillText(`${trip.departure_city || 'Départ'} → ${trip.arrival_city || 'Arrivée'}`, 48, 118);
  context.fillStyle = '#5d6b73';
  context.font = '20px sans-serif';
  context.fillText(`${trip.departure_station || ''} → ${trip.arrival_station || ''}`, 48, 152);

  const rows = [
    ['Date', formatDate(trip.departure_date)],
    ['Départ', trip.departure_time || '—'],
    ['Arrivée', trip.arrival_time || '—'],
    ['Siège', booking.seat_number || '—'],
    ['Passager', booking.passenger_name || '—'],
    ['Téléphone', booking.passenger_phone || '—'],
    ['Mail', booking.passenger_email || '—'],
    ['Véhicule', [trip.bus_label, trip.bus_type].filter(Boolean).join(' · ') || '—'],
    ['Code', booking.reservation_code],
    ['Statut', STATUS_LABELS[booking.status] || booking.status],
    ['Prix', formatPrice(booking.total_price)],
  ];
  let y = 210;
  rows.forEach(([label, value]) => {
    context.fillStyle = '#6b787f';
    context.font = '600 16px sans-serif';
    context.fillText(label, 48, y);
    context.fillStyle = '#1d2932';
    context.font = '600 20px sans-serif';
    y = wrapText(context, value, 220, y, 520, 26);
    y += 8;
  });

  const image = await new Promise((resolve, reject) => {
    const qr = new Image();
    qr.onload = () => resolve(qr);
    qr.onerror = reject;
    qr.src = qrUrl;
  });
  context.drawImage(image, 800, 180, 240, 240);
  context.fillStyle = '#5d6b73';
  context.font = '16px sans-serif';
  context.textAlign = 'center';
  context.fillText(booking.reservation_code, 920, 444);
  context.textAlign = 'left';

  const link = document.createElement('a');
  link.download = `billet-${booking.reservation_code}.png`;
  link.href = canvas.toDataURL('image/png');
  link.click();
}

function TicketQr({ value }) {
  const [src, setSrc] = useState('');

  useEffect(() => {
    let stopped = false;
    QRCode.toDataURL(value, { margin: 1, width: 180, errorCorrectionLevel: 'M' })
      .then((url) => {
        if (!stopped) setSrc(url);
      })
      .catch(() => {
        if (!stopped) setSrc('');
      });
    return () => {
      stopped = true;
    };
  }, [value]);

  if (!src) return <div className="traveler-ticket-qr-placeholder" aria-hidden="true" />;
  return <img src={src} width={180} height={180} alt="Code QR du billet" />;
}

export default function TravelerTickets() {
  const navigate = useNavigate();
  const [bookings, setBookings] = useState([]);
  const [error, setError] = useState('');

  useEffect(() => {
    const token = tokenManager.getToken();
    if (!token || tokenManager.getUser()?.role !== 'client') {
      navigate('/voyageur/connexion', { replace: true });
      return undefined;
    }

    fetch(resolveApiMobileUrl('client_bookings.php'), {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    })
      .then(async (response) => {
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success) {
          throw new Error(payload?.message || 'Impossible de charger les billets.');
        }
        setBookings(Array.isArray(payload.bookings) ? payload.bookings : (payload.data || []));
      })
      .catch((exception) => setError(exception.message));

    return undefined;
  }, [navigate]);

  return (
    <section>
      <h1>Mes billets</h1>
      {error && <div className="traveler-alert" role="alert">{error}</div>}
      <div className="traveler-results">
        {bookings.map((booking) => {
          const trip = booking.trip || {};
          const qrValue = booking.ticket?.qr_payload || booking.reservation_code;
          const status = STATUS_LABELS[booking.status] || booking.status;
          return (
            <article className="traveler-ticket" key={booking.id}>
              <div className="traveler-ticket-main">
                <p className="traveler-muted">{trip.company_name || 'Compagnie'}</p>
                <h2>{trip.departure_city || 'Départ'} → {trip.arrival_city || 'Arrivée'}</h2>
                <p className="traveler-muted">
                  {trip.departure_station || 'Gare de départ'} → {trip.arrival_station || 'Gare d’arrivée'}
                </p>
                <dl className="traveler-ticket-facts">
                  <div><dt>Date</dt><dd>{formatDate(trip.departure_date)}</dd></div>
                  <div><dt>Départ</dt><dd>{trip.departure_time || '—'}</dd></div>
                  <div><dt>Arrivée</dt><dd>{trip.arrival_time || '—'}</dd></div>
                  <div><dt>Siège</dt><dd>{booking.seat_number || '—'}</dd></div>
                  <div><dt>Passager</dt><dd>{booking.passenger_name || '—'}</dd></div>
                  <div><dt>Téléphone</dt><dd>{booking.passenger_phone || '—'}</dd></div>
                  {booking.passenger_email ? <div className="traveler-ticket-wide"><dt>Mail</dt><dd>{booking.passenger_email}</dd></div> : null}
                  {(trip.bus_label || trip.bus_type) ? (
                    <div><dt>Véhicule</dt><dd>{[trip.bus_label, trip.bus_type].filter(Boolean).join(' · ')}</dd></div>
                  ) : null}
                  <div><dt>Code</dt><dd>{booking.reservation_code}</dd></div>
                  <div><dt>Statut</dt><dd>{status}</dd></div>
                  <div><dt>Prix</dt><dd>{formatPrice(booking.total_price)}</dd></div>
                </dl>
              </div>
              <div className="traveler-ticket-side">
                <button type="button" className="traveler-button secondary traveler-ticket-download" onClick={() => downloadTicket(booking)}>
                  Télécharger
                </button>
                <div className="traveler-ticket-qr">
                  <TicketQr value={qrValue} />
                  <span>{booking.reservation_code}</span>
                </div>
              </div>
            </article>
          );
        })}
        {bookings.length === 0 && !error && (
          <p className="traveler-muted">Aucun billet pour le moment. <Link to="/voyageur">Réserver un trajet</Link></p>
        )}
      </div>
    </section>
  );
}
