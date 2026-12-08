<?php
/**
 * Управление пользователями (только администратор).
 *
 * Все изменения выполняются под блокировкой users.json (users_update),
 * поэтому параллельные запросы не теряют записи.
 */

declare(strict_types=1);

const CMK_BULK_MAX_ROWS = 500;
const CMK_BULK_MAX_CHARS = 200000;

/** Количество активных администраторов в списке. */
function users_active_admin_count(array $users): int
{
    $n = 0;
    foreach ($users as $u) {
        if (($u['role'] ?? '') === 'admin' && user_is_active($u)) {
            $n++;
        }
    }
    return $n;
}

/** Строка разбора одного пользовательского запроса на массовое создание. */
function bulk_parse_text(string $text, array $existingLogins): array
{
    $items = [];
    $errors = [];
    $idx = 0;
    $existing = $existingLogins;
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $idx++;
        if ($idx > CMK_BULK_MAX_ROWS) {
            $errors[] = 'Превышен лимит строк: ' . CMK_BULK_MAX_ROWS . '.';
            break;
        }
        $parts = array_map('trim', preg_split('/[;\t]/', $line));
        if (count($parts) < 3) {
            $errors[] = "Строка $idx: нужно 3 поля через «;».";
            continue;
        }
        [$org, $dirRaw, $dateRaw] = [$parts[0], $parts[1], $parts[2]];
        $email = $parts[3] ?? '';
        $cat = category_resolve_input($dirRaw);
        $iso = norm_date($dateRaw);
        $rowErr = [];
        if ($org === '') {
            $rowErr[] = 'пустая организация';
        }
        if ($cat === null || $cat === 'other') {
            $rowErr[] = 'неизвестное направление «' . $dirRaw . '»';
        }
        if ($iso === null) {
            $rowErr[] = 'неверная дата «' . $dateRaw . '»';
        }
        if ($email !== '' && !is_email($email)) {
            $rowErr[] = 'некорректный email';
        }
        if ($rowErr) {
            $errors[] = "Строка $idx: " . implode(', ', $rowErr);
            continue;
        }
        $login = gen_login($existing);
        $existing[] = $login;
        $items[] = [
            'org' => clean_str($org, 200), 'email' => $email, 'categories' => [$cat],
            'expires' => $iso, 'login' => $login, 'password' => gen_password(), 'role' => 'user',
        ];
    }
    return ['items' => $items, 'errors' => $errors];
}

function api_users(string $action, string $method, array $body): bool
{
    switch ($action) {
        case 'users_list':
            api_require_method($method, 'GET');
            require_admin();
            $list = array_map(function (array $u): array {
                $p = user_public($u);
                $p['access_state'] = user_access_state($u);
                return $p;
            }, users_all());
            json_response(['ok' => true, 'users' => $list]);
            return true;

        case 'user_save':
            api_require_method($method, 'POST');
            $admin = require_admin();
            $editing = clean_str($body['editing'] ?? '', 40);
            $norm = user_normalize_input($body, $editing === '');
            if (!$norm['ok']) {
                json_response(['ok' => false, 'error' => $norm['error']], 422);
            }
            $d = $norm['data'];
            if ($editing !== '' && $editing === (string) $admin['login'] && ($d['role'] !== 'admin' || !$d['active'])) {
                json_response(['ok' => false, 'error' => 'Нельзя снять с себя права администратора или отключить себя.'], 422);
            }

            $result = users_update(function (array &$users) use ($editing, $d): array {
                foreach ($users as $u) {
                    if ((string) ($u['login'] ?? '') === $d['login'] && $d['login'] !== $editing) {
                        return ['ok' => false, 'error' => 'Такой логин уже существует.', 'code' => 422];
                    }
                }
                if ($editing !== '') {
                    foreach ($users as &$u) {
                        if ((string) ($u['login'] ?? '') !== $editing) {
                            continue;
                        }
                        // нельзя оставить систему без активного администратора
                        $wasAdmin = ($u['role'] ?? '') === 'admin' && user_is_active($u);
                        $willBeAdmin = $d['role'] === 'admin' && $d['active'];
                        if ($wasAdmin && !$willBeAdmin && users_active_admin_count($users) <= 1) {
                            unset($u);
                            return ['ok' => false, 'error' => 'Нельзя снять права с последнего администратора.', 'code' => 422];
                        }
                        $u['login'] = $d['login'];
                        $u['org'] = $d['org'];
                        $u['email'] = $d['email'];
                        $u['role'] = $d['role'];
                        $u['categories'] = $d['categories'];
                        $u['expires'] = $d['expires'];
                        $u['active'] = $d['active'];
                        if ($d['password'] !== '') {
                            $u['password_hash'] = password_hash($d['password'], PASSWORD_DEFAULT);
                            // смена пароля завершает все сессии пользователя
                            $u['session_epoch'] = (int) ($u['session_epoch'] ?? 0) + 1;
                        }
                        unset($u);
                        return ['ok' => true];
                    }
                    return ['ok' => false, 'error' => 'Пользователь не найден.', 'code' => 404];
                }
                $users[] = [
                    'login' => $d['login'],
                    'password_hash' => password_hash($d['password'], PASSWORD_DEFAULT),
                    'role' => $d['role'], 'org' => $d['org'], 'email' => $d['email'],
                    'categories' => $d['categories'], 'expires' => $d['expires'],
                    'active' => $d['active'], 'session_epoch' => 0,
                    'created' => date('c'),
                ];
                return ['ok' => true];
            });
            if (empty($result['ok'])) {
                json_response(['ok' => false, 'error' => $result['error']], (int) $result['code']);
            }
            json_response(['ok' => true]);
            return true;

        case 'user_delete':
            api_require_method($method, 'POST');
            $admin = require_admin();
            $login = clean_str($body['login'] ?? '', 40);
            if ($login === (string) $admin['login']) {
                json_response(['ok' => false, 'error' => 'Нельзя удалить текущего пользователя.'], 422);
            }
            $result = users_update(function (array &$users) use ($login): array {
                $target = null;
                foreach ($users as $u) {
                    if ((string) ($u['login'] ?? '') === $login) {
                        $target = $u;
                    }
                }
                if ($target === null) {
                    return ['ok' => false, 'error' => 'Пользователь не найден.', 'code' => 404];
                }
                if (($target['role'] ?? '') === 'admin' && user_is_active($target) && users_active_admin_count($users) <= 1) {
                    return ['ok' => false, 'error' => 'Нельзя удалить последнего администратора.', 'code' => 422];
                }
                $users = array_values(array_filter($users, fn($u) => (string) ($u['login'] ?? '') !== $login));
                return ['ok' => true];
            });
            if (empty($result['ok'])) {
                json_response(['ok' => false, 'error' => $result['error']], (int) $result['code']);
            }
            json_response(['ok' => true]);
            return true;

        case 'users_bulk_preview':
            api_require_method($method, 'POST');
            require_admin();
            $text = (string) ($body['text'] ?? '');
            if (strlen($text) > CMK_BULK_MAX_CHARS) {
                json_response(['ok' => false, 'error' => 'Слишком большой список.'], 413);
            }
            $existing = array_map(fn($u) => (string) ($u['login'] ?? ''), users_all());
            $r = bulk_parse_text($text, $existing);
            json_response(['ok' => true, 'items' => $r['items'], 'errors' => $r['errors']]);
            return true;

        case 'users_bulk_create':
            api_require_method($method, 'POST');
            require_admin();
            $items = $body['items'] ?? [];
            if (!is_array($items) || $items === []) {
                json_response(['ok' => false, 'error' => 'Нет данных для создания.'], 422);
            }
            if (count($items) > CMK_BULK_MAX_ROWS) {
                json_response(['ok' => false, 'error' => 'Превышен лимит строк: ' . CMK_BULK_MAX_ROWS . '.'], 422);
            }
            // каждая строка проверяется на сервере заново: клиенту не доверяем
            $checked = [];
            foreach ($items as $i => $it) {
                if (!is_array($it)) {
                    json_response(['ok' => false, 'error' => 'Строка ' . ($i + 1) . ': неверный формат.'], 422);
                }
                $it['role'] = 'user';
                $it['categories'] = is_array($it['categories'] ?? null) ? $it['categories'] : [];
                $it['password'] = (string) ($it['password'] ?? '') !== '' ? (string) $it['password'] : gen_password();
                $norm = user_normalize_input($it, true);
                if (!$norm['ok']) {
                    json_response(['ok' => false, 'error' => 'Строка ' . ($i + 1) . ': ' . $norm['error']], 422);
                }
                $checked[] = $norm['data'];
            }

            $result = users_update(function (array &$users) use ($checked): array {
                $logins = array_map(fn($u) => (string) ($u['login'] ?? ''), $users);
                $created = 0;
                foreach ($checked as $d) {
                    $login = $d['login'];
                    if (in_array($login, $logins, true)) {
                        $login = gen_login($logins);
                    }
                    $logins[] = $login;
                    $users[] = [
                        'login' => $login,
                        'password_hash' => password_hash($d['password'], PASSWORD_DEFAULT),
                        'role' => 'user', 'org' => $d['org'], 'email' => $d['email'],
                        'categories' => $d['categories'], 'expires' => $d['expires'],
                        'active' => true, 'session_epoch' => 0, 'created' => date('c'),
                    ];
                    $created++;
                }
                return ['created' => $created];
            });
            json_response(['ok' => true, 'created' => $result['created']]);
            return true;
    }
    return false;
}
