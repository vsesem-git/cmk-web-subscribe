<?php
/**
 * Тесты без внешних зависимостей. Запуск: php tests/run.php
 *
 * Данные пишутся во временный каталог (CMK_DATA_DIR), боевые данные не трогаются.
 * Сетевых запросов нет: проверки SSRF используют только IP-литералы.
 */

declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/cmk-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
putenv('CMK_DATA_DIR=' . $tmp . '/data');
define('CMK_TEST_MODE', true);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'cmk-tests';
ini_set('session.save_path', $tmp);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$failed = [];

function check(string $name, bool $cond, string $info = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed[] = $name . ($info !== '' ? ' — ' . $info : '');
}

/** Выполнить запрос API. Возвращает [код, данные, сырой вывод (CSV/JSON-экспорт)]. */
function call_api(string $method, string $action, array $query = [], array $body = []): array
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = $query + ['action' => $action];
    $GLOBALS['__raw_body'] = $body === [] ? '' : json_encode($body, JSON_UNESCAPED_UNICODE);
    unset($GLOBALS['__current_user']);
    ob_start();
    try {
        api_dispatch($method, $action, $_GET);
        $out = (string) ob_get_clean();
        return [200, [], $out];   // обработчик-экспорт завершился без ApiHalt
    } catch (ApiHalt $h) {
        ob_end_clean();
        return [$h->status, $h->payload, ''];
    }
}

// ---------- Чистые функции ----------

check('norm_date dotted', norm_date('01.02.2026') === '2026-02-01');
check('norm_date iso', norm_date('2026-02-01') === '2026-02-01');
check('norm_date invalid day', norm_date('31.02.2026') === null);
check('norm_date garbage', norm_date('завтра') === null);

check('email ok', is_email('user@example.com'));
check('email bad', !is_email('user@@example'));

check('csv formula escaped', csv_safe('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")");
check('csv minus escaped', csv_safe('-1+1') === "'-1+1");
check('csv plain kept', csv_safe('Иванов') === 'Иванов');

check('safe url https', is_safe_http_url('https://example.com/a'));
check('unsafe url javascript', !is_safe_http_url('javascript:alert(1)'));
check('unsafe url data', !is_safe_http_url('data:text/html,hi'));

check('source url plain http rejected', source_url_error('http://93.184.216.34/x') !== null);
check('source url loopback rejected', source_url_error('https://127.0.0.1/x') !== null);
check('source url private rejected', source_url_error('https://10.0.0.5/x') !== null);
check('source url metadata rejected', source_url_error('https://169.254.169.254/x') !== null);
check('source url with credentials rejected', source_url_error('https://u:p@93.184.216.34/x') !== null);

check('category ЖКХ', category_of_direction('ЖКХ') === 'zhkh');
check('category alias газоснабжение', category_of_direction('Газоснабжение') === 'gas');
check('category unknown → other', category_of_direction('Космос') === 'other');
check('user cannot pick other', category_normalize_user(['other']) === null);
check('all wins', category_normalize_user(['zhkh', 'all']) === ['all']);
check('strict resolve unknown', category_resolve_input('Космос') === null);

check('password length', strlen(gen_password()) === CMK_MIN_PASSWORD);

// ---------- Доступ к вебинарам ----------

$admin = ['login' => 'boss', 'role' => 'admin', 'categories' => ['all'], 'expires' => '2000-01-01'];
$active = ['login' => 'ivan', 'role' => 'user', 'categories' => ['zhkh'], 'expires' => '2999-01-01'];
$expired = ['login' => 'olds', 'role' => 'user', 'categories' => ['all'], 'expires' => '2000-01-01'];
$wZhkh = ['id' => '1', 'category' => 'zhkh'];
$wEco = ['id' => '2', 'category' => 'eco'];

check('admin sees everything even expired', user_can_see_webinar($admin, $wEco));
check('active sees own category', user_can_see_webinar($active, $wZhkh));
check('active not other category', !user_can_see_webinar($active, $wEco));
check('expired sees nothing', !user_can_see_webinar($expired, $wZhkh));
check('anonymous sees nothing', !user_can_see_webinar(null, $wZhkh));
check('access state expired', user_access_state($expired) === 'expired');
check('access state admin', user_access_state($admin) === 'admin');

// ---------- Лимиты и хранилище ----------

for ($i = 0; $i < 5; $i++) {
    rl_hit('test', 'k', 60);
}
check('rate limit blocks after max', rl_blocked('test', 'k', 5, 60));
rl_reset('test', 'k');
check('rate limit reset', !rl_blocked('test', 'k', 5, 60));

store_update(DATA_DIR . '/roundtrip.json', [], function (array &$d): void {
    $d['a'] = 1;
});
$rt = store_read(DATA_DIR . '/roundtrip.json', []);
check('store_update persists', ($rt['a'] ?? null) === 1);

// ---------- Сквозной сценарий API ----------

// подготовка: администратор, пользователь, пользователь с истёкшей подпиской
store_write(USERS_FILE, ['users' => [
    ['login' => 'admin1', 'password_hash' => password_hash('Admin-pass-1', PASSWORD_DEFAULT), 'role' => 'admin',
        'org' => 'ЦМК', 'email' => 'admin@example.com', 'categories' => ['all'], 'expires' => '', 'active' => true, 'session_epoch' => 0],
    ['login' => 'ivan', 'password_hash' => password_hash('Ivan-pass-1', PASSWORD_DEFAULT), 'role' => 'user',
        'org' => 'Орг', 'email' => 'ivan@example.com', 'categories' => ['zhkh'], 'expires' => '2999-01-01', 'active' => true, 'session_epoch' => 0],
    ['login' => 'olds', 'password_hash' => password_hash('Olds-pass-1', PASSWORD_DEFAULT), 'role' => 'user',
        'org' => 'Орг', 'email' => 'olds@example.com', 'categories' => ['all'], 'expires' => '2000-01-01', 'active' => true, 'session_epoch' => 0],
]]);
store_write(WEBINARS_FILE, ['webinars' => [
    ['id' => 'w1', 'date' => '2999-03-01', 'time' => '10:00', 'speaker' => 'Петров', 'title' => 'ЖКХ тема', 'price' => 0,
        'direction' => 'ЖКХ', 'link_participant' => 'https://example.com/join', 'link_recording' => 'javascript:alert(1)'],
    ['id' => 'w2', 'date' => '2999-03-02', 'time' => '11:00', 'speaker' => 'Сидоров', 'title' => 'Экология тема', 'price' => 500,
        'direction' => 'Экология', 'link_participant' => 'https://example.com/eco', 'link_recording' => ''],
]]);
settings_update(function (array &$s): void {
    $s['smtp'] = ['host' => 'smtp.example.com', 'port' => 465, 'secure' => 'ssl', 'user' => 'u', 'pass' => 'secret',
        'from_email' => 'noreply@example.com', 'from_name' => 'Test'];
});

// без CSRF — отказ
[$code] = call_api('POST', 'login', [], ['login' => 'ivan', 'password' => 'Ivan-pass-1']);
check('login without csrf → 419', $code === 419, "code=$code");

[$code, $me] = call_api('GET', 'me');
$csrf = (string) ($me['csrf'] ?? '');
check('me returns csrf', $csrf !== '');

[$code, $r] = call_api('POST', 'login', [], ['login' => 'ivan', 'password' => 'wrong', 'csrf' => $csrf]);
check('bad password → 401', $code === 401, "code=$code");

[$code, $r] = call_api('POST', 'login', [], ['login' => 'ivan', 'password' => 'Ivan-pass-1', 'csrf' => $csrf]);
check('good login → 200', $code === 200, "code=$code");
$csrf = (string) ($r['csrf'] ?? '');
check('login response has no hash', !isset($r['user']['password_hash']));

[$code, $r] = call_api('GET', 'webinars');
check('webinars list filtered by category', $code === 200 && count($r['webinars'] ?? []) === 1, json_encode($r['webinars'] ?? null, JSON_UNESCAPED_UNICODE));
$w = $r['webinars'][0] ?? [];
check('recording javascript: link dropped', ($w['link_recording'] ?? 'x') === '');
check('participant link visible to owner', ($w['link_participant'] ?? '') === 'https://example.com/join');

[$code] = call_api('POST', 'user_save', [], ['login' => 'x', 'csrf' => $csrf]);
check('non-admin cannot save users → 403', $code === 403, "code=$code");

$GLOBALS['__mail_transport'] = static fn(string $to, string $subject, string $html, array $smtp): array
    => ['ok' => true, 'error' => '', 'detail' => ''];
[$code, $r] = call_api('POST', 'mail_send', [], ['type' => 'access', 'webinar_id' => 'w1', 'email' => 'ivan@example.com', 'csrf' => $csrf]);
check('user mail to own address → 200', $code === 200, "code=$code");

[$code] = call_api('POST', 'mail_send', [], ['type' => 'access', 'webinar_id' => 'w1', 'email' => 'stranger@example.com', 'csrf' => $csrf]);
check('user mail to foreign address → 403', $code === 403, "code=$code");

[$code] = call_api('POST', 'mail_send', [], ['type' => 'invite', 'webinar_id' => 'w1', 'email' => 'ivan@example.com', 'csrf' => $csrf]);
check('user cannot send invite → 403', $code === 403, "code=$code");

[$code] = call_api('POST', 'mail_send', [], ['type' => 'access', 'webinar_id' => 'w2', 'email' => 'ivan@example.com', 'csrf' => $csrf]);
check('user cannot mail webinar of other category → 404', $code === 404, "code=$code");

[$code] = call_api('POST', 'settings_save', [], ['source_url' => 'https://127.0.0.1/x', 'csrf' => $csrf]);
check('non-admin cannot change settings → 403', $code === 403, "code=$code");

[$code] = call_api('GET', 'config_export');
check('non-admin cannot export config → 403', $code === 403, "code=$code");

// администратор
[$code, $r] = call_api('POST', 'login', [], ['login' => 'admin1', 'password' => 'Admin-pass-1', 'csrf' => $csrf]);
check('admin login ok', $code === 200);
$csrf = (string) ($r['csrf'] ?? '');

[$code, , $exportOut] = call_api('GET', 'config_export');
check('export produced JSON', $code === 200 && str_contains($exportOut, '"settings"'), "code=$code");
check('export has no smtp password', !str_contains($exportOut, '"secret"'));

[$code] = call_api('POST', 'user_delete', [], ['login' => 'admin1', 'csrf' => $csrf]);
check('admin cannot delete self → 422', $code === 422, "code=$code");

[$code] = call_api('POST', 'user_save', [], ['editing' => 'admin1', 'login' => 'admin1', 'role' => 'user',
    'categories' => ['all'], 'email' => 'admin@example.com', 'csrf' => $csrf]);
check('admin cannot demote self → 422', $code === 422, "code=$code");

[$code, $r] = call_api('POST', 'users_bulk_preview', [], ['text' => "Орг;ЖКХ;01.03.2999\nОрг2;Космос;01.03.2999", 'csrf' => $csrf]);
check('bulk preview reports unknown direction', $code === 200 && count($r['errors'] ?? []) === 1 && count($r['items'] ?? []) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));

[$code] = call_api('POST', 'users_bulk_create', [], ['items' => [['login' => 'bad!', 'categories' => ['zhkh'], 'csrf' => 'x']], 'csrf' => $csrf]);
check('bulk create revalidates on server', $code === 422, "code=$code");

[$code, , $csvOut] = call_api('GET', 'logs_export', ['type' => 'views']);
check('admin export csv → 200', $code === 200 && str_starts_with($csvOut, "\xEF\xBB\xBF"), "code=$code");

[$code] = call_api('POST', 'settings_save', [], ['source_url' => 'https://127.0.0.1/x', 'csrf' => $csrf]);
check('settings reject internal source → 422', $code === 422, "code=$code");

// CSRF при неверном токене на изменяющем запросе
[$code] = call_api('POST', 'presets_save', [], ['presets' => [], 'csrf' => 'bad']);
check('bad csrf → 419', $code === 419, "code=$code");

// ---------- Итог ----------

// уборка
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);

echo "passed: $passed, failed: " . count($failed) . "\n";
foreach ($failed as $f) {
    echo "FAIL: $f\n";
}
exit($failed === [] ? 0 : 1);
