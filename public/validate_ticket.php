<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode([
    'success' => false,
    'message' => 'La validation publique des billets est fermée. Utilisez l’espace gare connecté.',
], JSON_UNESCAPED_UNICODE);
