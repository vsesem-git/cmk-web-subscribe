<?php
/**
 * Создание или обновление пользователя из командной строки.
 *
 *   php bin/make-user.php --login=admin --role=admin
 *   php bin/make-user.php --login=ivan --categories=all --expires=2030-12-31 --email=ivan@example.com
 *   php bin/make-user.php --login=admin --reset-password           # новый пароль существующему
 *
 * Пароль генерируется, если не задан через --password. Он печатается один раз — сохраните его.
 * Направления: all или список ключей/подписей через запятую (ЖКХ, eco, ...).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Скрипт запускается только из командной строки.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

function mu_fail(string $message): never
{
    fwrite(STDERR, 'Ошибка: ' . $message . PHP_EOL);
    exit(1);
}

$opt = getopt('', ['login:', 'role:', 'password:', 'categories:', 'expires:', 'email:', 'org:', 'reset-password', 'help']);
if (isset($opt['help']) || !isset($opt['login'])) {
    echo "Использование: php bin/make-user.php --login=LOGIN [--role=admin|user] [--password=...]\n"
        . "  [--categories=all|zhkh,eco] [--expires=ГГГГ-ММ-ДД] [--email=...] [--org=...] [--reset-password]\n";
    exit(isset($opt['help']) ? 0 : 1);
}

$login = trim((string) $opt['login']);
$role = (string) ($opt['role'] ?? 'user');
if (!in_array($role, ['admin', 'user'], true)) {
    mu_fail('роль должна быть admin или user.');
}
if (!is_valid_login($login)) {
    mu_fail('логин: 3–20 символов (буквы, цифры, «_»).');
}

// направления: допускаем ключ, подпись или синоним; неизвестное значение — ошибка
$rawCats = trim((string) ($opt['categories'] ?? 'all'));
$cats = [];
foreach (array_filter(array_map('trim', explode(',', $rawCats))) as $c) {
    $key = category_resolve_input($c);
    if ($key === null) {
        mu_fail("неизвестное направление «{$c}». Список: all, " . implode(', ', array_diff(category_keys(), ['other'])) . '.');
    }
    $cats[] = $key;
}

$password = isset($opt['password']) ? (string) $opt['password'] : gen_password();
$reset = isset($opt['reset-password']);
$existing = users_find($login);
if ($existing !== null && !$reset) {
    mu_fail("пользователь «{$login}» уже есть. Чтобы сменить пароль и права, добавьте --reset-password.");
}

$norm = user_normalize_input([
    'login' => $login,
    'role' => $role,
    'categories' => $cats,
    'expires' => (string) ($opt['expires'] ?? ''),
    'email' => (string) ($opt['email'] ?? ''),
    'org' => (string) ($opt['org'] ?? ''),
    'password' => $password,
    'active' => true,
], $existing === null);
if (!$norm['ok']) {
    mu_fail($norm['error']);
}
$d = $norm['data'];

$action = users_update(function (array &$users) use ($d): string {
    foreach ($users as $i => $u) {
        if ((string) ($u['login'] ?? '') !== $d['login']) {
            continue;
        }
        $users[$i]['role'] = $d['role'];
        $users[$i]['org'] = $d['org'];
        $users[$i]['email'] = $d['email'];
        $users[$i]['categories'] = $d['categories'];
        $users[$i]['expires'] = $d['expires'];
        $users[$i]['active'] = true;
        $users[$i]['password_hash'] = password_hash($d['password'], PASSWORD_DEFAULT);
        // новый пароль завершает все прежние сессии пользователя
        $users[$i]['session_epoch'] = (int) ($u['session_epoch'] ?? 0) + 1;
        return 'обновлён';
    }
    $users[] = [
        'login' => $d['login'],
        'password_hash' => password_hash($d['password'], PASSWORD_DEFAULT),
        'role' => $d['role'], 'org' => $d['org'], 'email' => $d['email'],
        'categories' => $d['categories'], 'expires' => $d['expires'],
        'active' => true, 'session_epoch' => 0, 'created' => date('c'),
    ];
    return 'создан';
});

echo "Пользователь {$action}: {$d['login']} (роль {$d['role']}, направления: " . implode(', ', $d['categories']) . ")\n";
echo "Пароль: {$d['password']}\n";
