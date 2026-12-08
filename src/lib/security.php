<?php
/**
 * Безопасность: заголовки, сессия, CSRF, авторизация и роли.
 *
 * Сессия хранит только логин пользователя и «версию сессии» (sv).
 * При каждом запросе пользователь перечитывается из users.json: если он удалён,
 * отключён, сменил пароль или завершены все его сессии (sv изменилась) —
 * вход считается недействительным.
 */

declare(strict_types=1);

/** Базовые HTTP-заголовки безопасности (для страниц и API). */
function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; "
        . "img-src 'self' data:; "
        . "style-src 'self' 'unsafe-inline'; "
        . "script-src 'self'; "
        . "connect-src 'self'; "
        . "font-src 'self'; "
        . "frame-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/** Запустить сессию, защититься от фиксации и привязать её к User-Agent. */
function session_boot(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'secure' => $secure,
            'samesite' => 'Strict',
        ]);
        session_name('cmk_sid');
        ini_set('session.use_strict_mode', '1');
        session_start();
    }
    $ua = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if (!isset($_SESSION['__ua'])) {
        session_renew();
        $_SESSION['__ua'] = $ua;
    } elseif (!hash_equals((string) $_SESSION['__ua'], $ua)) {
        $_SESSION = [];
        session_renew();
        $_SESSION['__ua'] = $ua;
        auth_reset_cache();
    }
}

/** Сменить ID сессии (защита от фиксации), только если сессия активна (в CLI и тестах её нет). */
function session_renew(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/** CSRF-токен текущей сессии. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf'];
}

/** Проверка CSRF-токена (строгое сравнение). */
function csrf_check(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf'])
        && hash_equals((string) $_SESSION['csrf'], $token);
}

/* ---------- Авторизация ---------- */

function user_is_active(array $u): bool
{
    return ($u['active'] ?? true) !== false;
}

/** Текущий пользователь (без служебных полей) или null. Результат кэшируется на запрос. */
function current_user(): ?array
{
    if (array_key_exists('__current_user', $GLOBALS)) {
        return $GLOBALS['__current_user'];
    }
    $GLOBALS['__current_user'] = null;
    $login = $_SESSION['uid'] ?? '';
    if (!is_string($login) || $login === '') {
        return null;
    }
    $u = users_find($login);
    if ($u === null || !user_is_active($u)
        || (int) ($u['session_epoch'] ?? 0) !== (int) ($_SESSION['sv'] ?? -1)) {
        auth_forget();
        return null;
    }
    $GLOBALS['__current_user'] = user_public($u);
    return $GLOBALS['__current_user'];
}

/** Сбросить кэш текущего пользователя (после входа/выхода/изменений). */
function auth_reset_cache(): void
{
    unset($GLOBALS['__current_user']);
}

/** Зафиксировать вход: новая ID сессии, привязка к логину и версии сессии. */
function auth_login(array $u): void
{
    session_renew();
    $_SESSION['uid'] = (string) $u['login'];
    $_SESSION['sv'] = (int) ($u['session_epoch'] ?? 0);
    unset($_SESSION['csrf']);
    auth_reset_cache();
}

/** Сбросить вход текущей сессии. */
function auth_forget(): void
{
    unset($_SESSION['uid'], $_SESSION['sv']);
    auth_reset_cache();
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function is_admin(): bool
{
    $u = current_user();
    return $u !== null && ($u['role'] ?? '') === 'admin';
}

/** Требовать вход; иначе 401. */
function require_login(): array
{
    $u = current_user();
    if ($u === null) {
        json_response(['ok' => false, 'error' => 'Требуется вход'], 401);
    }
    return $u;
}

/** Требовать роль администратора; иначе 403. */
function require_admin(): array
{
    $u = require_login();
    if (($u['role'] ?? '') !== 'admin') {
        json_response(['ok' => false, 'error' => 'Недостаточно прав'], 403);
    }
    return $u;
}

/** Проверка CSRF для изменяющих запросов; иначе 419. */
function require_csrf(string $token): void
{
    if (!csrf_check($token)) {
        json_response(['ok' => false, 'error' => 'Сессия устарела. Обновите страницу.'], 419);
    }
}
