<?php
/**
 * Маршрутизация API: ?action=... Все изменяющие запросы (POST/PUT/DELETE)
 * требуют CSRF-токен, включая вход.
 *
 * Каждый модуль возвращает true, если обработал действие (и завершил ответ).
 */

declare(strict_types=1);

/**
 * Обработать запрос к API. Завершает ответ через json_response().
 *
 * @param array $query параметры строки запроса (обычно $_GET)
 */
function api_dispatch(string $method, string $action, array $query): void
{
    log_maybe_autoprune();

    $body = [];
    if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        $body = read_json_body();
        $token = (string) ($body['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        require_csrf($token);
    }

    if (api_core($action, $method, $query, $body)) {
        return;
    }
    if (api_users($action, $method, $body)) {
        return;
    }
    if (api_settings($action, $method, $body, $query)) {
        return;
    }
    if (api_mail($action, $method, $body)) {
        return;
    }
    if (api_logs($action, $method, $query, $body)) {
        return;
    }
    json_response(['ok' => false, 'error' => 'Неизвестное действие.'], 404);
}

/**
 * Требуемый метод для действия. Несоответствие → 405.
 */
function api_require_method(string $method, string $expected): void
{
    if ($method !== $expected) {
        json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
    }
}
