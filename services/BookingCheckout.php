<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/GeniusPayClient.php';

final class BookingCheckout
{
    public function __construct(private PDO $pdo)
    {
    }

    public function start(array $user, array $input): array
    {
        $tripId = (int) ($input['trip_id'] ?? 0);
        $seatNumber = trim((string) ($input['seat_number'] ?? ''));
        $passengerName = trim((string) ($input['passenger_name'] ?? ''));
        $passengerPhone = trim((string) ($input['passenger_phone'] ?? ''));
        $passengerEmail = strtolower(trim((string) ($input['passenger_email'] ?? $user['email'] ?? '')));

        if ($tripId < 1 || $seatNumber === '' || $passengerName === '' || $passengerPhone === '') {
            throw new InvalidArgumentException('Tous les champs sont obligatoires.');
        }
        if (filter_var($passengerEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Indiquez l’adresse mail qui doit recevoir la réservation.');
        }
        if (mb_strlen($seatNumber) > 10 || mb_strlen($passengerName) > 100) {
            throw new InvalidArgumentException('Les informations du passager sont trop longues.');
        }

        $this->releaseExpiredHolds();

        $this->pdo->beginTransaction();
        try {
            $tripStatement = $this->pdo->prepare(
                "SELECT id, price, available_seats, status
                 FROM trips
                 WHERE id = :id AND status = 'publie'
                 LIMIT 1 FOR UPDATE"
            );
            $tripStatement->execute([':id' => $tripId]);
            $trip = $tripStatement->fetch(PDO::FETCH_ASSOC);

            if (!$trip || (int) $trip['available_seats'] < 1) {
                $this->pdo->rollBack();
                throw new RuntimeException('Ce trajet n’a plus de place.', 404);
            }

            $amount = (int) round((float) $trip['price']);
            if ($amount < 200 || abs($amount - (float) $trip['price']) > 0.001) {
                $this->pdo->rollBack();
                throw new RuntimeException('Le prix de ce trajet ne peut pas être encaissé en francs CFA entiers.', 422);
            }

            $seatStatement = $this->pdo->prepare(
                'SELECT id FROM bookings WHERE trip_id = :trip_id AND seat_number = :seat_number LIMIT 1 FOR UPDATE'
            );
            $seatStatement->execute([
                ':trip_id' => $tripId,
                ':seat_number' => $seatNumber,
            ]);
            if ($seatStatement->fetchColumn()) {
                $this->pdo->rollBack();
                throw new RuntimeException('Ce siège est déjà réservé.', 409);
            }

            $reservationCode = $this->reservationCode();
            $idempotencyKey = $this->uuidV4();
            $insertBooking = $this->pdo->prepare(
                "INSERT INTO bookings (
                    client_id, trip_id, seat_number, seat_label, passenger_name, passenger_phone, passenger_email,
                    reservation_code, total_price, status, created_at, updated_at
                 ) VALUES (
                    :client_id, :trip_id, :seat_number, :seat_label, :passenger_name, :passenger_phone, :passenger_email,
                    :reservation_code, :total_price, 'pending', NOW(), NOW()
                 )"
            );
            $insertBooking->execute([
                ':client_id' => (int) $user['id'],
                ':trip_id' => $tripId,
                ':seat_number' => $seatNumber,
                ':seat_label' => $seatNumber,
                ':passenger_name' => $passengerName,
                ':passenger_phone' => $passengerPhone,
                ':passenger_email' => $passengerEmail,
                ':reservation_code' => $reservationCode,
                ':total_price' => $amount,
            ]);
            $bookingId = (int) $this->pdo->lastInsertId();

            $decrement = $this->pdo->prepare(
                'UPDATE trips SET available_seats = available_seats - 1, updated_at = NOW()
                 WHERE id = :id AND available_seats > 0'
            );
            $decrement->execute([':id' => $tripId]);
            if ($decrement->rowCount() !== 1) {
                throw new RuntimeException('Ce trajet n’a plus de place.', 409);
            }

            $insertPayment = $this->pdo->prepare(
                "INSERT INTO payments (
                    booking_id, amount, payment_method, status, reference, idempotency_key, currency, created_at
                 ) VALUES (
                    :booking_id, :amount, 'geniuspay', 'pending', :reference, :idempotency_key, 'XOF', NOW()
                 )"
            );
            $insertPayment->execute([
                ':booking_id' => $bookingId,
                ':amount' => $amount,
                ':reference' => $reservationCode,
                ':idempotency_key' => $idempotencyKey,
            ]);
            $paymentId = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
                throw new RuntimeException('Ce siège est déjà réservé.', 409);
            }
            throw $exception;
        }

        $client = new GeniusPayClient();
        if (!$client->isConfigured()) {
            $this->releaseBooking($bookingId, 'failed', 'GeniusPay non configuré');
            throw new RuntimeException('Le paiement GeniusPay n’est pas encore configuré.', 503);
        }

        $payload = [
            'reference' => $reservationCode,
            'amount' => $amount,
            'currency' => 'XOF',
            'country_code' => 'CI',
            'idempotency_key' => $idempotencyKey,
            'customer_phone' => (string) ($user['phone_number'] ?? $passengerPhone),
            'description' => 'Billet TransportCI ' . $reservationCode,
            'metadata' => [
                'booking_id' => (string) $bookingId,
                'seat' => $seatNumber,
            ],
        ];
        $email = trim((string) ($user['email'] ?? ''));
        if ($email !== '') {
            $payload['customer_email'] = $email;
        }

        $publicBase = transportci_public_base_url();
        if ($publicBase !== null) {
            $returnUrl = $publicBase . '/voyageur/paiement?ref=' . rawurlencode($reservationCode);
            $payload['success_url'] = $returnUrl;
            $payload['cancel_url'] = $returnUrl . '&cancelled=1';
        }

        try {
            $remote = $client->initiate($payload);
        } catch (GeniusPayException $exception) {
            $this->releaseBooking($bookingId, 'failed', 'Initiation GeniusPay refusée');
            throw new RuntimeException($exception->getMessage(), $exception->status >= 400 ? $exception->status : 502);
        }

        $checkoutUrl = trim((string) ($remote['checkout_url'] ?? ''));
        if ($checkoutUrl === '') {
            $this->releaseBooking($bookingId, 'failed', 'Lien de paiement absent');
            throw new RuntimeException('GeniusPay n’a pas renvoyé de page de paiement.', 502);
        }

        $update = $this->pdo->prepare(
            'UPDATE payments
             SET geniuspay_transaction_id = :transaction_id,
                 transaction_id = :transaction_id,
                 geniuspay_status = :status
             WHERE id = :id'
        );
        $update->execute([
            ':transaction_id' => mb_substr((string) ($remote['transaction_id'] ?? ''), 0, 64),
            ':status' => mb_substr((string) ($remote['status'] ?? 'pending_checkout'), 0, 40),
            ':id' => $paymentId,
        ]);
        $this->recordEvent($paymentId, $bookingId, 'payment.initiated', 'Paiement GeniusPay ouvert.');
        $this->sendReservationEmail($bookingId, false);

        return [
            'reference' => $reservationCode,
            'booking_id' => $bookingId,
            'amount' => $amount,
            'currency' => 'XOF',
            'checkout_url' => $checkoutUrl,
        ];
    }

    public function statusForClient(int $clientId, string $reference): array
    {
        $payment = $this->findPayment($reference);
        if (!$payment || (int) $payment['client_id'] !== $clientId) {
            throw new RuntimeException('Réservation introuvable.', 404);
        }

        if ($payment['payment_status'] === 'pending') {
            $this->reconcile($reference);
            $payment = $this->findPayment($reference) ?: $payment;
        }

        return $this->present($payment);
    }

    public function reconcile(string $reference): void
    {
        $payment = $this->findPayment($reference);
        if (!$payment) {
            return;
        }

        $client = new GeniusPayClient();
        if (!$client->isConfigured()) {
            return;
        }

        $remote = $client->getPayment($reference);
        $this->applyRemoteStatus($payment, $remote);
    }

    public function applyRemoteStatus(array $payment, array $remote): void
    {
        $status = (string) ($remote['status'] ?? '');
        $amount = isset($remote['amount']) ? (int) $remote['amount'] : -1;
        $currency = strtoupper((string) ($remote['currency'] ?? ''));
        $expected = (int) round((float) $payment['amount']);

        if ($amount !== $expected || $currency !== 'XOF') {
            throw new RuntimeException('Le montant confirmé par GeniusPay ne correspond pas à la réservation.');
        }

        if ($status === 'completed') {
            $this->markPaid((int) $payment['booking_id'], $status, (string) ($remote['transaction_id'] ?? ''));
            return;
        }

        if (in_array($status, ['failed', 'cancelled', 'expired'], true)) {
            $this->releaseBooking((int) $payment['booking_id'], $status, 'Paiement ' . $status);
            return;
        }

        if ($status === 'refunded') {
            $this->releaseBooking((int) $payment['booking_id'], 'refunded', 'Paiement remboursé');
            return;
        }

        $this->rememberStatus((int) $payment['payment_id'], $status, (string) ($remote['transaction_id'] ?? ''));
    }

    public function releaseExpiredHolds(): void
    {
        $statement = $this->pdo->query(
            "SELECT b.id
             FROM bookings b
             INNER JOIN payments p ON p.booking_id = b.id
             WHERE b.status = 'pending'
               AND p.payment_method = 'geniuspay'
               AND p.status = 'pending'
               AND p.created_at < (NOW() - INTERVAL 20 MINUTE)"
        );
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $bookingId) {
            $this->releaseBooking((int) $bookingId, 'expired', 'Délai de paiement dépassé');
        }
    }

    private function markPaid(int $bookingId, string $remoteStatus, string $transactionId): void
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT b.id, b.status AS booking_status, b.reservation_code, b.passenger_name,
                        b.seat_label, b.seat_number, b.trip_id, b.client_id, b.total_price,
                        p.id AS payment_id, p.status AS payment_status
                 FROM bookings b
                 INNER JOIN payments p ON p.booking_id = b.id
                 WHERE b.id = :id
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute([':id' => $bookingId]);
            $booking = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$booking) {
                $this->pdo->rollBack();
                return;
            }

            if ($booking['booking_status'] === 'paid' || $booking['payment_status'] === 'success') {
                $this->rememberStatus((int) $booking['payment_id'], $remoteStatus, $transactionId);
                $this->pdo->commit();
                return;
            }

            $paymentUpdate = $this->pdo->prepare(
                "UPDATE payments
                 SET status = 'success', paid_at = NOW(), geniuspay_status = :remote_status,
                     geniuspay_transaction_id = COALESCE(NULLIF(:transaction_id, ''), geniuspay_transaction_id)
                 WHERE id = :id AND status = 'pending'"
            );
            $paymentUpdate->execute([
                ':remote_status' => mb_substr($remoteStatus, 0, 40),
                ':transaction_id' => mb_substr($transactionId, 0, 64),
                ':id' => (int) $booking['payment_id'],
            ]);
            if ($paymentUpdate->rowCount() !== 1) {
                $this->pdo->commit();
                return;
            }

            $bookingUpdate = $this->pdo->prepare(
                "UPDATE bookings SET status = 'paid', updated_at = NOW() WHERE id = :id AND status = 'pending'"
            );
            $bookingUpdate->execute([':id' => $bookingId]);

            $seat = (string) ($booking['seat_label'] ?: $booking['seat_number']);
            $ticketCheck = $this->pdo->prepare('SELECT id FROM tickets WHERE booking_id = :id LIMIT 1');
            $ticketCheck->execute([':id' => $bookingId]);
            if (!$ticketCheck->fetchColumn()) {
                $insertTicket = $this->pdo->prepare(
                    "INSERT INTO tickets (booking_id, qr_payload, passenger_name, seat_number, trip_id, status, price)
                     VALUES (:booking_id, :qr_payload, :passenger_name, :seat_number, :trip_id, 'valide', :price)"
                );
                $insertTicket->execute([
                    ':booking_id' => $bookingId,
                    ':qr_payload' => 'TCI-' . strtoupper(bin2hex(random_bytes(16))),
                    ':passenger_name' => $booking['passenger_name'],
                    ':seat_number' => $seat,
                    ':trip_id' => (int) $booking['trip_id'],
                    ':price' => (int) round((float) $booking['total_price']),
                ]);
            }

            if ($booking['client_id'] !== null) {
                $notification = $this->pdo->prepare(
                    "INSERT INTO notifications (user_id, title, message, type, is_read, created_at)
                     VALUES (:user_id, 'Billet confirmé', :message, 'info', 0, NOW())"
                );
                $notification->execute([
                    ':user_id' => (int) $booking['client_id'],
                    ':message' => 'Le paiement de la réservation ' . $booking['reservation_code'] . ' est confirmé. Votre billet est disponible.',
                ]);
            }

            $this->recordEvent((int) $booking['payment_id'], $bookingId, 'payment.completed', 'Paiement GeniusPay confirmé.');
            $this->pdo->commit();
            $this->sendReservationEmail($bookingId, true);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function releaseBooking(int $bookingId, string $remoteStatus, string $reason): void
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT b.id, b.status, b.trip_id, b.seat_number, p.id AS payment_id, p.status AS payment_status
                 FROM bookings b
                 INNER JOIN payments p ON p.booking_id = b.id
                 WHERE b.id = :id
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute([':id' => $bookingId]);
            $booking = $statement->fetch(PDO::FETCH_ASSOC);
            $canRelease = $booking && ($booking['status'] === 'pending' || ($remoteStatus === 'refunded' && $booking['status'] === 'paid'));
            if (!$booking || !$canRelease) {
                if ($booking) {
                    $this->rememberStatus((int) $booking['payment_id'], $remoteStatus, '');
                }
                $this->pdo->commit();
                return;
            }

            $releasedSeat = 'x' . $bookingId;
            $updateBooking = $this->pdo->prepare(
                "UPDATE bookings
                 SET status = 'cancelled', seat_number = :seat_number, updated_at = NOW()
                 WHERE id = :id AND status IN ('pending', 'paid')"
            );
            $updateBooking->execute([
                ':seat_number' => mb_substr($releasedSeat, 0, 10),
                ':id' => $bookingId,
            ]);

            if ($updateBooking->rowCount() === 1) {
                $usedTicket = $this->pdo->prepare(
                    "SELECT id FROM tickets WHERE booking_id = :id AND status IN ('utilisé', 'utilise') LIMIT 1"
                );
                $usedTicket->execute([':id' => $bookingId]);
                if (!$usedTicket->fetchColumn()) {
                    $restore = $this->pdo->prepare(
                        'UPDATE trips SET available_seats = available_seats + 1, updated_at = NOW() WHERE id = :id'
                    );
                    $restore->execute([':id' => (int) $booking['trip_id']]);
                }
            }

            if ($booking['payment_status'] === 'pending') {
                $updatePayment = $this->pdo->prepare(
                    "UPDATE payments SET status = 'failed', geniuspay_status = :remote_status WHERE id = :id AND status = 'pending'"
                );
                $updatePayment->execute([
                    ':remote_status' => mb_substr($remoteStatus, 0, 40),
                    ':id' => (int) $booking['payment_id'],
                ]);
            }

            $this->rememberStatus((int) $booking['payment_id'], $remoteStatus, '');
            $this->recordEvent((int) $booking['payment_id'], $bookingId, 'payment.' . $remoteStatus, $reason);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function rememberStatus(int $paymentId, string $remoteStatus, string $transactionId): void
    {
        if ($remoteStatus === '') {
            return;
        }
        $statement = $this->pdo->prepare(
            'UPDATE payments
             SET geniuspay_status = :status,
                 geniuspay_transaction_id = COALESCE(NULLIF(:transaction_id, \'\'), geniuspay_transaction_id)
             WHERE id = :id'
        );
        $statement->execute([
            ':status' => mb_substr($remoteStatus, 0, 40),
            ':transaction_id' => mb_substr($transactionId, 0, 64),
            ':id' => $paymentId,
        ]);
    }

    private function findPayment(string $reference): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT p.id AS payment_id, p.amount, p.status AS payment_status, p.geniuspay_status,
                    p.reference, b.id AS booking_id, b.client_id, b.status AS booking_status,
                    b.reservation_code, b.seat_label, b.passenger_name, b.total_price
             FROM payments p
             INNER JOIN bookings b ON b.id = p.booking_id
             WHERE p.reference = :reference
             LIMIT 1"
        );
        $statement->execute([':reference' => $reference]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function present(array $payment): array
    {
        $paid = $payment['payment_status'] === 'success' && $payment['booking_status'] === 'paid';
        $failed = in_array((string) $payment['geniuspay_status'], ['failed', 'cancelled', 'expired', 'refunded'], true)
            || $payment['payment_status'] === 'failed';

        return [
            'reference' => $payment['reference'],
            'booking_status' => $payment['booking_status'],
            'payment_status' => $payment['payment_status'],
            'geniuspay_status' => $payment['geniuspay_status'],
            'amount' => (int) round((float) $payment['amount']),
            'currency' => 'XOF',
            'seat' => $payment['seat_label'],
            'passenger_name' => $payment['passenger_name'],
            'state' => $paid ? 'paid' : ($failed ? 'failed' : 'pending'),
        ];
    }

    private function recordEvent(int $paymentId, int $bookingId, string $eventType, string $message): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO payment_events (payment_id, booking_id, event_type, message) VALUES (:payment_id, :booking_id, :event_type, :message)'
        );
        $statement->execute([
            ':payment_id' => $paymentId,
            ':booking_id' => $bookingId,
            ':event_type' => mb_substr($eventType, 0, 80),
            ':message' => mb_substr($message, 0, 255),
        ]);
    }

    private function reservationCode(): string
    {
        return 'R' . gmdate('ymd') . strtoupper(bin2hex(random_bytes(3)));
    }

    private function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function sendReservationEmail(int $bookingId, bool $confirmed): void
    {
        try {
            $statement = $this->pdo->prepare(
                "SELECT b.reservation_code, b.passenger_name, b.passenger_email, b.seat_label, b.seat_number,
                        b.total_price, u.email AS account_email,
                        t.departure_date, t.departure_time,
                        c.name AS company_name,
                        COALESCE(NULLIF(v1.nom, ''), NULLIF(s1.city, ''), s1.name) AS departure_city,
                        COALESCE(NULLIF(v2.nom, ''), NULLIF(s2.city, ''), s2.name) AS arrival_city
                 FROM bookings b
                 INNER JOIN users u ON u.id = b.client_id
                 INNER JOIN trips t ON t.id = b.trip_id
                 INNER JOIN companies c ON c.id = t.company_id
                 INNER JOIN stations s1 ON s1.id = t.departure_station_id
                 INNER JOIN stations s2 ON s2.id = t.arrival_station_id
                 LEFT JOIN villes v1 ON v1.id = s1.id_ville
                 LEFT JOIN villes v2 ON v2.id = s2.id_ville
                 WHERE b.id = :id
                 LIMIT 1"
            );
            $statement->execute([':id' => $bookingId]);
            $booking = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$booking) {
                return;
            }

            $email = strtolower(trim((string) ($booking['passenger_email'] ?: $booking['account_email'])));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }

            $time = substr((string) $booking['departure_time'], 0, 5);
            $price = number_format((float) $booking['total_price'], 0, ',', ' ') . ' F CFA';
            require_once __DIR__ . '/EmailService.php';
            (new EmailService())->sendReservationEmail(
                $email,
                (string) $booking['passenger_name'],
                (string) $booking['reservation_code'],
                trim((string) $booking['departure_city']) . ' → ' . trim((string) $booking['arrival_city']),
                trim((string) $booking['departure_date'] . ' · ' . $time),
                (string) ($booking['seat_label'] ?: $booking['seat_number']),
                (string) $booking['company_name'],
                $price,
                $confirmed
            );
        } catch (Throwable $exception) {
            error_log('Mail de réservation non envoyé : ' . $exception->getMessage());
        }
    }
}
