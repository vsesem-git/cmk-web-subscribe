<?php
/**
 * Точка входа API: /api/?action=... (JSON).
 * Все ответы — JSON с заголовками безопасности; изменяющие запросы требуют CSRF.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

send_security_headers();
session_boot();

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');
if ($action === '' || !preg_match('/^[a-z_]{2,40}$/', $action)) {
    json_response(['ok' => false, 'error' => 'Не указано действие.'], 400);
}

api_dispatch($method, $action, $_GET);
