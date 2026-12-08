<?php
/**
 * Базовые действия API: сессия (me), вход и выход, список вебинаров, просмотры.
 */

declare(strict_types=1);

/** Состояние доступа для ответа клиенту. */
function access_payload(array $u): array
{
    $state = user_access_state($u);
    return [
        'state' => $state,                     // admin | active | expired
        'expires' => (string) ($u['expires'] ?? ''),
        'days_left' => user_days_left($u),
    ];
}

function api_core(string $action, string $method, array $query, array $body): bool
{
    switch ($action) {
        case 'me':
            api_require_method($method, 'GET');
            $s = settings_get();
            $user = current_user();
            json_response([
                'ok' => true,
                'authenticated' => $user !== null,
                'user' => $user,
                'access' => $user ? access_payload($user) : null,
                'csrf' => csrf_token(),
                'brand' => ['short' => BRAND_SHORT, 'full' => BRAND_FULL],
                'features' => $s['features'],
                'show_past' => $s['show_past'],
                'col_fonts' => $s['col_fonts'],
                'col_widths' => $s['col_widths'],
                'view' => $s['view'],
                'columns' => $s['columns'],
                'field_map' => $s['field_map'],
                'cat_overrides' => $s['cat_overrides'],
                'presets' => $s['presets'],
                'categories' => category_list_for_client(is_array($s['cat_overrides']) ? $s['cat_overrides'] : []),
            ]);
            return true;

        case 'login':
            api_require_method($method, 'POST');
            return api_login($body);

        case 'logout':
            api_require_method($method, 'POST');
            auth_forget();
            $_SESSION = [];
            session_regenerate_id(true);
            json_response(['ok' => true, 'csrf' => csrf_token()]);
            return true;

        case 'webinars':
            api_require_method($method, 'GET');
            $user = require_login();
            if (($query['fresh'] ?? '') === '1') {
                webinars_cache_clear();
            }
            json_response([
                'ok' => true,
                'webinars' => webinars_for_user($user),
                'access' => access_payload($user),
                'cabinet' => CABINET_BASE,
                'my_views' => array_map(fn($v) => (string) $v['webinar_id'], user_view_summary((string) $user['login'])),
            ]);
            return true;

        case 'log_view':
            api_require_method($method, 'POST');
            $user = require_login();
            $w = webinar_find($body['webinar_id'] ?? null);
            if ($w === null || !user_can_see_webinar($user, $w)) {
                json_response(['ok' => false, 'error' => 'Вебинар не найден.'], 404);
            }
            log_view((string) $user['login'], (string) $w['id'], (string) $w['title']);
            json_response(['ok' => true]);
            return true;

        case 'my_views':
            api_require_method($method, 'GET');
            $user = require_login();
            if (!feature_on('my_views') && ($user['role'] ?? '') !== 'admin') {
                json_response(['ok' => false, 'error' => 'Раздел отключён администратором.'], 403);
            }
            json_response([
                'ok' => true,
                'views' => user_view_summary((string) $user['login']),
                'user' => $user,
            ]);
            return true;
    }
    return false;
}

/** Вход: проверка лимитов, пароля, активности; фиксация сессии. */
function api_login(array $body): bool
{
    $login = clean_str($body['login'] ?? '', 40);
    $pass = (string) ($body['password'] ?? '');
    $ip = client_ip();

    if (rl_blocked('login-ip', $ip, LIMIT_LOGIN_PER_IP, LIMIT_LOGIN_WINDOW)
        || ($login !== '' && rl_blocked('login', $login, LIMIT_LOGIN_PER_LOGIN, LIMIT_LOGIN_WINDOW))) {
        log_login($login, false, 'rate_limited');
        json_response(['ok' => false, 'error' => 'Слишком много попыток. Повторите через несколько минут.'], 429);
    }

    $u = $login !== '' ? users_find($login) : null;
    // одинаковое время ответа, даже если пользователя нет
    static $dummy = null;
    $dummy ??= password_hash(random_bytes(12), PASSWORD_DEFAULT);
    $valid = password_verify($pass, (string) ($u['password_hash'] ?? $dummy));
    if ($u === null || !$valid) {
        rl_hit('login', $login, LIMIT_LOGIN_WINDOW);
        rl_hit('login-ip', $ip, LIMIT_LOGIN_WINDOW);
        log_login($login, false, 'bad_credentials');
        json_response(['ok' => false, 'error' => 'Неверный логин или пароль.'], 401);
    }
    if (!user_is_active($u)) {
        log_login($login, false, 'disabled');
        json_response(['ok' => false, 'error' => 'Аккаунт отключён. Обратитесь к администратору.'], 403);
    }

    rl_reset('login', $login);
    auth_login($u);
    user_touch_login((string) $u['login'], $ip);
    log_login((string) $u['login'], true);
    $fresh = users_find((string) $u['login']) ?? $u;
    json_response([
        'ok' => true,
        'user' => user_public($fresh),
        'access' => access_payload($fresh),
        'csrf' => csrf_token(),
    ]);
    return true;
}
