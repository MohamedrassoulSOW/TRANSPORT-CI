<?php

ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/http.php';
transportci_send_cors(['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS']);
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }

    $payload = [
        'success' => false,
        'message' => 'Erreur serveur PHP.',
    ];
    if (!transportci_is_production()) {
        $payload['debug'] = $error['message'];
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/auth.php';

// Déterminer la route
if (isset($_GET['url'])) {
    $route = rtrim($_GET['url'], '/');
} else {
    $requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $scriptName = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    $route = str_replace($scriptName, '', $requestUri);
    $route = trim($route, '/');
}

if ($route === '') {
    $route = '/';
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($route, ['/', 'index.php'], true)) {
    $frontendUrl = $_ENV['APP_FRONTEND_URL'] ?? $_SERVER['APP_FRONTEND_URL'] ?? 'http://localhost:3000';
    header('Location: ' . rtrim((string) $frontendUrl, '/') . '/', true, 302);
    exit;
}

$segments = explode('/', $route);
$method = $_SERVER['REQUEST_METHOD'];

// ============================================================
//  ROUTEUR PRINCIPAL (switch sur true)
// ============================================================
switch (true) {
    case ($segments[0] === 'api' && isset($segments[1], $segments[2])
        && $segments[1] === 'auth' && $segments[2] === 'session'):
        if ($method !== 'GET' || count($segments) !== 3) {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['success' => false, 'message' => 'Méthode non autorisée']);
            break;
        }

        echo json_encode(['success' => true, 'user' => requireAuth()], JSON_UNESCAPED_UNICODE);
        break;

    // API publique pour les trajets (sans authentification)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'trips'):
        require_once __DIR__ . '/../controllers/TripController.php';
        $controller = new TripController();

        if ($method === 'GET' && count($segments) === 2) {
            // GET /api/trips?from=...&to=...
            $controller->getTrips();
        } elseif ($method === 'GET' && count($segments) === 4 && is_numeric($segments[2]) && $segments[3] === 'seats') {
            // GET /api/trips/{id}/seats
            $controller->getSeatMap((int) $segments[2]);
        } elseif ($method === 'GET' && count($segments) === 3 && is_numeric($segments[2])) {
            // GET /api/trips/{id}
            $controller->getTrip((int)$segments[2]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // API publique pour les gares d'une compagnie (sans authentification)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'companies' && isset($segments[2]) && is_numeric($segments[2]) && isset($segments[3]) && $segments[3] === 'stations'):
        require_once __DIR__ . '/../controllers/StationController.php';
        $controller = new StationController();

        if ($method === 'GET' && count($segments) === 4) {
            // GET /api/companies/{id}/stations
            $controller->getCompanyStations((int)$segments[2]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'stations' && count($segments) === 2):
        require_once __DIR__ . '/../controllers/StationController.php';
        $controller = new StationController();
        if ($method === 'GET') {
            $controller->getPublicStations();
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'station' && isset($segments[2])):
        require_once __DIR__ . '/../controllers/StationDashboardController.php';
        $controller = new StationDashboardController();
        $user = requireAuth(['chef_gare']);

        if ($method === 'GET' && $segments[2] === 'dashboard' && count($segments) === 3) {
            $controller->getDashboard($user);
        } elseif ($method === 'GET' && $segments[2] === 'report' && count($segments) === 3) {
            $controller->getReport($user);
        } elseif ($segments[2] === 'cash' && count($segments) === 3 && $method === 'GET') {
            $controller->getCashMovements($user);
        } elseif ($segments[2] === 'cash' && count($segments) === 3 && $method === 'POST') {
            $controller->createCashMovement($user);
        } elseif ($method === 'POST' && $segments[2] === 'trips' && count($segments) === 3) {
            $controller->createTrip($user);
        } elseif ($method === 'POST' && $segments[2] === 'schedules' && count($segments) === 3) {
            $controller->createTripSchedule($user);
        } elseif ($method === 'POST' && $segments[2] === 'schedules'
            && count($segments) === 5 && is_numeric($segments[3]) && $segments[4] === 'activate') {
            $controller->activateTripSchedule($user, (int) $segments[3]);
        } else {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Route non trouvée']);
        }
        break;

    // API réservations (mobile)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'bookings'):
        require_once __DIR__ . '/../controllers/BookingController.php';
        $controller = new BookingController();

        if ($method === 'POST' && count($segments) === 2) {
            $user = requireAuth(['client']);
            $controller->createBooking($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'me') {
            $user = requireAuth(['client']);
            $controller->getMyBookings($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[2] !== 'me' && $segments[3] === 'cancel' && is_numeric($segments[2])) {
            $user = requireAuth(['client']);
            $controller->cancelBooking($user, (int) $segments[2]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // API portefeuille client
    case ($segments[0] === 'api' && isset($segments[1], $segments[2])
        && $segments[1] === 'client' && $segments[2] === 'wallet'):
        require_once __DIR__ . '/../controllers/ClientWalletController.php';
        $controller = new ClientWalletController();
        $user = requireAuth(['client']);

        if ($method === 'GET' && count($segments) === 3) {
            $controller->get($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[3] === 'recharge') {
            $controller->rechargeUnavailable();
        } else {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Route non trouvée']);
        }
        break;

    // Manifeste agent : trajets autorisés et réservations payées.
    case ($segments[0] === 'api' && isset($segments[1], $segments[2])
        && $segments[1] === 'agent' && $segments[2] === 'manifest'):
        require_once __DIR__ . '/../controllers/AgentManifestController.php';
        if ($method === 'GET' && count($segments) === 3) {
            $user = requireAuth(['agent', 'guichetier', 'chef_gare']);
            (new AgentManifestController())->get($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[3] === 'validate') {
            $user = requireAuth(['agent', 'guichetier', 'chef_gare']);
            (new AgentManifestController())->validate($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[3] === 'close') {
            $user = requireAuth(['agent', 'chef_gare']);
            (new AgentManifestController())->closeTrip($user);
        } else {
            http_response_code(405);
            header('Allow: GET, POST');
            echo json_encode(['success' => false, 'message' => 'Méthode non autorisée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1], $segments[2])
        && $segments[1] === 'agent' && $segments[2] === 'cashier'):
        require_once __DIR__ . '/../controllers/AgentCashierController.php';
        $user = requireAuth(['guichetier', 'chef_gare']);
        $controller = new AgentCashierController();

        if ($method === 'GET' && count($segments) === 4 && $segments[3] === 'pending') {
            $controller->getPendingBookings($user);
        } elseif (
            $method === 'POST'
            && count($segments) === 6
            && $segments[3] === 'bookings'
            && ctype_digit($segments[4])
            && $segments[5] === 'collect'
        ) {
            $controller->collectCashPayment($user, (int) $segments[4]);
        } else {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Route non trouvée']);
        }
        break;

    // API tickets (validation, historique et consultation)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'tickets'):
        require_once __DIR__ . '/../controllers/TicketController.php';
        require_once __DIR__ . '/../controllers/TicketValidationController.php';

        $db = Database::getInstance()->getConnection();

        // Route POST /api/tickets/validate
        if ($method === 'POST' && count($segments) === 3 && $segments[2] === 'validate') {
            require_once __DIR__ . '/../controllers/AgentManifestController.php';
            $user = requireAuth(['agent', 'guichetier', 'chef_gare']);
            (new AgentManifestController())->validate($user);
            break;
        }

        // Route GET /api/tickets/validation-history
        if ($method === 'GET' && count($segments) === 3 && $segments[2] === 'validation-history') {
            $user = requireAuth(['agent', 'guichetier']);
            $validationController = new TicketValidationController($db, (int) $user['id']);
            $validationController->getValidationHistory();
            break;
        }

        // Route GET /api/tickets/validation-history/stats
        if ($method === 'GET' && count($segments) === 4 && $segments[2] === 'validation-history' && $segments[3] === 'stats') {
            $user = requireAuth(['agent', 'guichetier']);
            $validationController = new TicketValidationController($db, (int) $user['id']);
            $validationController->getValidationStats();
            break;
        }

        // Route legacy consultation billet client
        $controller = new TicketController($db);
        if ($method === 'GET' && count($segments) === 3 && is_numeric($segments[2])) {
            $user = requireAuth(['client']);
            $controller->getTicket((int) $segments[2], $user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // API avis clients
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'reviews'):
        require_once __DIR__ . '/../controllers/ReviewController.php';
        $controller = new ReviewController();

        if ($method === 'POST' && count($segments) === 2) {
            $user = requireAuth(['client']);
            $controller->createReview($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'companies' && isset($segments[3]) && $segments[3] === 'reviews'):
        require_once __DIR__ . '/../controllers/ReviewController.php';
        $controller = new ReviewController();

        if ($method === 'GET' && is_numeric($segments[2])) {
            $controller->getCompanyReviews((int) $segments[2]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // API profile (utilisateur connecté)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'profile'):
        require_once __DIR__ . '/../controllers/ProfileController.php';
        $controller = new ProfileController();
        $user = requireAuth();

        if ($method === 'GET' && count($segments) === 2) {
            $controller->get($user);
        } elseif ($method === 'PUT' && count($segments) === 2) {
            $controller->update($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'company' && isset($segments[2]) && $segments[2] === 'create'):
        require_once __DIR__ . '/../controllers/CompanyController.php';
        $controller = new CompanyController();
        $user = requireAuth(['assistant']);

        if ($method === 'POST' && count($segments) === 3) {
            $controller->createCompany($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'companies' && count($segments) === 2):
        require_once __DIR__ . '/../controllers/CompanyController.php';
        $controller = new CompanyController();

        if ($method === 'GET') {
            $controller->getPublicCompanies();
        } elseif ($method === 'POST') {
            $user = requireAuth(['assistant']);
            $controller->createPartnerCompany($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // API compagnie (supervision partagée par assistant, agent, admin et admin ville)
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'company'):
        require_once __DIR__ . '/../controllers/CompanyController.php';
        $controller = new CompanyController();
        $allowedCompanyRoles = ['agent', 'admin', 'admin_ville', 'assistant'];
        if (
            count($segments) === 3
            && $segments[2] === 'buses'
            && $method === 'POST'
        ) {
            $allowedCompanyRoles[] = 'chef_gare';
        }
        $user = requireAuth($allowedCompanyRoles);

        if ($method === 'GET' && count($segments) === 3 && $segments[2] === 'me') {
            $controller->getMe($user);
        } elseif ($method === 'PUT' && count($segments) === 3 && $segments[2] === 'me') {
            $controller->updateMe($user);
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'profile-photo') {
            $controller->updateProfilePhoto($user);
        } elseif ($method === 'DELETE' && count($segments) === 3 && $segments[2] === 'profile-photo') {
            $controller->deleteProfilePhoto($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'activity') {
            $controller->getActivity($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'sessions') {
            $controller->getSessions($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[2] === 'session' && $segments[3] === 'logout') {
            $controller->endCurrentSession($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'dashboard') {
            $controller->getDashboardStats($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'people') {
            $controller->getCompanyPeople($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'agents') {
            $controller->getAgents($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'stations') {
            $controller->getStations($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'sales') {
            $controller->getSales($user);
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'stations') {
            if ($user['role'] === 'admin_ville') {
                $controller->createStationForAdminVille($user);
            } else {
                $controller->createStation($user);
            }
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'buses') {
            $controller->getBuses($user);
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'buses') {
            $controller->createBus($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'fleet-limit') {
            $controller->getFleetLimit($user);
        } elseif ($method === 'PUT' && count($segments) === 3 && $segments[2] === 'fleet-limit') {
            $controller->updateFleetLimit($user);
        } elseif ($method === 'PUT' && count($segments) === 4 && $segments[2] === 'buses' && is_numeric($segments[3])) {
            $controller->updateBus($user, (int) $segments[3]);
        } elseif ($method === 'DELETE' && count($segments) === 4 && $segments[2] === 'buses' && is_numeric($segments[3])) {
            $controller->deactivateBus($user, (int) $segments[3]);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'trips') {
            $controller->getTrips($user);
        } elseif ($method === 'GET' && count($segments) === 3 && $segments[2] === 'tickets') {
            $controller->getTickets($user);
        } elseif (in_array($method, ['POST', 'PUT', 'DELETE'], true) && isset($segments[2]) && $segments[2] === 'trips') {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Les trajets sont gérés par les chefs de gare depuis leur espace.',
            ], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'notifications'):
        require_once __DIR__ . '/../controllers/NotificationController.php';
        $controller = new NotificationController();
        $user = requireAuth(['client', 'assistant', 'chef_gare']);

        if ($method === 'GET' && count($segments) === 2) {
            $controller->listForUser($user);
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'read-all') {
            $controller->markAllRead($user);
        } elseif ($method === 'POST' && count($segments) === 3 && is_numeric($segments[2])) {
            $controller->markRead($user, (int) $segments[2]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // ============================================================
    // API AUTHENTIFICATION ET RÉINITIALISATION DE MOT DE PASSE
    // ============================================================
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'auth'):
        require_once __DIR__ . '/../controllers/PasswordResetController.php';
        $controller = new PasswordResetController();

        if ($method === 'GET' && count($segments) === 3 && $segments[2] === 'verify-reset-token') {
            $controller->verifyResetToken();
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'set-password') {
            $controller->setPassword();
        } elseif ($method === 'POST' && count($segments) === 3 && $segments[2] === 'request-password-reset') {
            $controller->requestPasswordReset();
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // ============================================================
    // API d’invitation hiérarchique, limitée au rôle et au périmètre de l’invitant
    // ============================================================
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'company' && isset($segments[2]) && $segments[2] === 'invites'):
        if ($method !== 'POST' || count($segments) !== 3) {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
            break;
        }

        $user = requireAuth(['assistant', 'admin_ville', 'chef_gare']);
        if ($user['role'] === 'assistant') {
            require_once __DIR__ . '/../controllers/AdminVilleController.php';
            (new AdminVilleController())->createAdminVille($user);
        } else {
            require_once __DIR__ . '/../controllers/ChefGareController.php';
            $controller = new ChefGareController();
            if ($user['role'] === 'admin_ville') {
                $controller->createChefGare($user);
            } else {
                $controller->createGuichetier($user);
            }
        }
        break;

    // ============================================================
    // API GESTION DES ADMINISTRATEURS DE VILLE (Assistant only)
    // ============================================================
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'admin' && isset($segments[2]) && $segments[2] === 'villes'):
        require_once __DIR__ . '/../controllers/AdminVilleController.php';
        $user = requireAuth(['assistant']);
        $controller = new AdminVilleController();

        if ($method === 'GET' && count($segments) === 3) {
            $controller->listVilles($user);
        } elseif ($method === 'POST' && count($segments) === 4 && $segments[3] === 'create') {
            $controller->createVille($user);
        } elseif ($method === 'PUT' && count($segments) === 4 && is_numeric($segments[3])) {
            $controller->updateVille($user, (int) $segments[3]);
        } elseif ($method === 'POST' && count($segments) === 3) {
            $controller->createAdminVille($user);
        } elseif ($method === 'GET' && count($segments) === 4 && $segments[3] === 'admins') {
            $controller->getAdminsVilles($user);
        } elseif ($method === 'DELETE' && count($segments) === 4 && is_numeric($segments[3])) {
            $controller->disableAdminVille($user, (int) $segments[3]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    // ============================================================
    // API GESTION DES CHEFS DE GARE (Admin Ville) ET GUICHETIERS
    // ============================================================
    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'admin' && isset($segments[2]) && $segments[2] === 'chefs-gare'):
        require_once __DIR__ . '/../controllers/ChefGareController.php';
        $controller = new ChefGareController();

        if ($method === 'POST' && count($segments) === 3) {
            $user = requireAuth(['admin_ville', 'assistant']);
            $controller->createChefGare($user);
        } elseif ($method === 'GET' && count($segments) === 3) {
            $user = requireAuth(['admin_ville', 'assistant']);
            $controller->getChefGaresByVille($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    case ($segments[0] === 'api' && isset($segments[1]) && $segments[1] === 'admin' && isset($segments[2]) && $segments[2] === 'guichetiers'):
        require_once __DIR__ . '/../controllers/ChefGareController.php';
        $controller = new ChefGareController();

        if ($method === 'POST' && count($segments) === 3) {
            $user = requireAuth(['chef_gare', 'assistant']);
            $controller->createGuichetier($user);
        } elseif ($method === 'GET' && count($segments) === 3) {
            $user = requireAuth(['chef_gare', 'assistant']);
            $controller->getGuichetiersByGare($user);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée']);
        }
        break;

    default:
        http_response_code(404);
        echo json_encode(['error' => 'Route non trouvée']);
        break;
}