<?php
/**
 * Пользователи: хранение, поиск, публичное представление, состояние подписки,
 * генерация логинов и паролей, валидация входных данных.
 *
 * Поля записи: login, password_hash, role (admin|user), org, email, categories,
 * expires (ГГГГ-ММ-ДД или ''), active (bool), session_epoch (int),
 * last_login, last_ip, login_count.
 */

declare(strict_types=1);

/** Все пользователи (без блокировки — для чтения). */
function users_all(): array
{
    $d = store_read(USERS_FILE, ['users' => []]);
    return array_values(is_array($d['users'] ?? null) ? $d['users'] : []);
}

/** Пользователь по логину или null. */
function users_find(string $login): ?array
{
    foreach (users_all() as $u) {
        if (is_array($u) && (string) ($u['login'] ?? '') === $login) {
            return $u;
        }
    }
    return null;
}

/**
 * Изменить список пользователей под блокировкой.
 * $fn получает список по ссылке и возвращает результат; при исключении запись не делается.
 */
function users_update(callable $fn): mixed
{
    return store_update(USERS_FILE, ['users' => []], function (array &$d) use ($fn): mixed {
        $list = array_values(is_array($d['users'] ?? null) ? $d['users'] : []);
        $result = $fn($list);
        $d = ['users' => array_values($list)];
        return $result;
    });
}

/** Публичное представление: без хеша пароля и служебной версии сессии. */
function user_public(array $u): array
{
    unset($u['password_hash'], $u['session_epoch']);
    return $u;
}

/** Состояние доступа: admin | active | expired. Администратор не ограничен сроком. */
function user_access_state(array $u): string
{
    if (($u['role'] ?? '') === 'admin') {
        return 'admin';
    }
    $exp = (string) ($u['expires'] ?? '');
    if ($exp !== '' && $exp < date('Y-m-d')) {
        return 'expired';
    }
    return 'active';
}

/** Сколько дней осталось до конца подписки (null — бессрочно). */
function user_days_left(array $u): ?int
{
    $exp = (string) ($u['expires'] ?? '');
    if ($exp === '') {
        return null;
    }
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $exp);
    if ($end === false) {
        return null;
    }
    $today = new DateTimeImmutable('today');
    return (int) $today->diff($end)->format('%r%a');
}

/** Обновить поля последнего входа. */
function user_touch_login(string $login, string $ip): void
{
    users_update(function (array &$users) use ($login, $ip): void {
        foreach ($users as &$u) {
            if (($u['login'] ?? '') === $login) {
                $u['last_login'] = date('c');
                $u['last_ip'] = $ip;
                $u['login_count'] = (int) ($u['login_count'] ?? 0) + 1;
                break;
            }
        }
        unset($u);
    });
}

/** Генерация логина: 4 латинские буквы, уникальные относительно $existing. */
function gen_login(array $existing): string
{
    $lat = 'abcdefghijklmnopqrstuvwxyz';
    do {
        $l = '';
        for ($i = 0; $i < 4; $i++) {
            $l .= $lat[random_int(0, 25)];
        }
    } while (in_array($l, $existing, true));
    return $l;
}

/** Минимальная длина пароля, задаваемого вручную или генерируемого. */
const CMK_MIN_PASSWORD = 8;

/** Генерация пароля: 8 символов, есть цифра, заглавная, строчная и спецсимвол. */
function gen_password(): string
{
    $digits = '23456789';
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnpqrstuvwxyz';
    $sym = '!#$%*+-?';
    $all = $digits . $upper . $lower;
    $chars = [
        $digits[random_int(0, strlen($digits) - 1)],
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $sym[random_int(0, strlen($sym) - 1)],
    ];
    while (count($chars) < CMK_MIN_PASSWORD) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/**
 * Проверка и нормализация данных пользователя из запроса.
 * Возвращает ['ok' => true, 'data' => [...]] или ['ok' => false, 'error' => '...'].
 */
function user_normalize_input(array $b, bool $isNew): array
{
    $login = clean_str($b['login'] ?? '', 40);
    $email = clean_str($b['email'] ?? '', 254);
    $org = clean_str($b['org'] ?? '', 200);
    $role = (($b['role'] ?? 'user') === 'admin') ? 'admin' : 'user';
    $cats = category_normalize_user(is_array($b['categories'] ?? null) ? $b['categories'] : []);
    $expRaw = clean_str($b['expires'] ?? '', 20);
    $exp = $expRaw === '' ? '' : norm_date($expRaw);
    $active = array_key_exists('active', $b) ? (bool) $b['active'] : true;
    $pass = (string) ($b['password'] ?? '');

    if (!is_valid_login($login)) {
        return ['ok' => false, 'error' => 'Логин: 3–20 символов (буквы, цифры, «_»).'];
    }
    if ($email !== '' && !is_email($email)) {
        return ['ok' => false, 'error' => 'Некорректный email.'];
    }
    if ($cats === null) {
        return ['ok' => false, 'error' => 'Выберите хотя бы одно направление.'];
    }
    if ($expRaw !== '' && $exp === null) {
        return ['ok' => false, 'error' => 'Дата окончания подписки указана неверно.'];
    }
    if ($isNew && strlen($pass) < CMK_MIN_PASSWORD) {
        return ['ok' => false, 'error' => 'Пароль: не менее ' . CMK_MIN_PASSWORD . ' символов.'];
    }
    if (!$isNew && $pass !== '' && strlen($pass) < CMK_MIN_PASSWORD) {
        return ['ok' => false, 'error' => 'Пароль: не менее ' . CMK_MIN_PASSWORD . ' символов.'];
    }
    return ['ok' => true, 'data' => [
        'login' => $login, 'email' => $email, 'org' => $org, 'role' => $role,
        'categories' => $cats, 'expires' => (string) $exp, 'active' => $active, 'password' => $pass,
    ]];
}
