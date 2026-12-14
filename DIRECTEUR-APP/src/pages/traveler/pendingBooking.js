const STORAGE_KEY = 'transportci_pending_booking';

export function savePendingBooking(booking) {
  sessionStorage.setItem(STORAGE_KEY, JSON.stringify(booking));
}

export function readPendingBooking() {
  try {
    const booking = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null');
    if (!booking || !booking.tripId) return null;
    return booking;
  } catch {
    return null;
  }
}

export function clearPendingBooking() {
  sessionStorage.removeItem(STORAGE_KEY);
}

export function pendingBookingPath() {
  const booking = readPendingBooking();
  return booking ? `/voyageur/reserver/${booking.tripId}` : '/voyageur';
}
