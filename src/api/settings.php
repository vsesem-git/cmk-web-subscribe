<?php
/**
 * Настройки приложения: SMTP, источник, функции, вид, колонки, направления, журналы, конфигурация.
 * Чтение доступно вошедшим (без пароля SMTP), запись — только администратору.
 */

declare(strict_types=1);

/** Настройки для клиента: пароль SMTP не отдаётся, только признак «задан». */
function settings_public(array $s): array
{
    $smtp = $s['smtp'] ?? [];
    $safe = $s;
    $safe['smtp'] = [
        'host' => $smtp['host'] ?? '',
        'port' => $smtp['port'] ?? 465,
        'secure' => $smtp['secure'] ?? 'ssl',
        'user' => $smtp['user'] ?? '',
        'from_email' => $smtp['from_email'] ?? '',
        'from_name' => $smtp['from_name'] ?? MAIL_FROM_NAME,
        'pass_set' => !empty($smtp['pass']),
    ];
    return $safe;
}

/** Проверка и нормализация блока SMTP из запроса. Возвращает [данные, ошибка|null]. */
function smtp_normalize(array $in, array $cur): array
{
    $secure = strtolower((string) ($in['secure'] ?? 'ssl'));
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
        $secure = 'ssl';
    }
    $port = (int) ($in['port'] ?? 465);
    if ($port < 1 || $port > 65535) {
        return [null, 'Порт SMTP должен быть от 1 до 65535.'];
    }
    $fromEmail = clean_str($in['from_email'] ?? '', 254);
    if ($fromEmail !== '' && !is_email($fromEmail)) {
        return [null, 'Некорректный email отправителя.'];
    }
    $pass = (isset($in['pass']) && $in['pass'] !== '') ? (string) $in['pass'] : (string) ($cur['smtp']['pass'] ?? '');
    return [[
        'host' => clean_str($in['host'] ?? '', 253),
        'port' => $port,
        'secure' => $secure,
        'user' => clean_str($in['user'] ?? '', 200),
        'from_email' => $fromEmail,
        'from_name' => clean_str($in['from_name'] ?? '', 100) ?: MAIL_FROM_NAME,
        'pass' => $pass,
    ], null];
}

function api_settings(string $action, string $method, array $body, array $query): bool
{
    switch ($action) {
        case 'settings_get':
            api_require_method($method, 'GET');
            require_login();
            json_response(['ok' => true, 'settings' => settings_public(settings_get())]);
            return true;

        case 'settings_save':
            api_require_method($method, 'POST');
            require_admin();
            $cur = settings_get();
            [$smtp, $err] = smtp_normalize(is_array($body['smtp'] ?? null) ? $body['smtp'] : [], $cur);
            if ($err !== null) {
                json_response(['ok' => false, 'error' => $err], 422);
            }
            $src = trim((string) ($body['source_url'] ?? ($cur['source_url'] ?? '')));
            if ($src !== '') {
                $srcErr = source_url_error($src);
                if ($srcErr !== null) {
                    json_response(['ok' => false, 'error' => $srcErr], 422);
                }
            }
            settings_update(function (array &$s) use ($smtp, $src, $body): void {
                $s['smtp'] = $smtp;
                $s['source_url'] = $src;
                $s['show_past'] = (bool) ($body['show_past'] ?? ($s['show_past'] ?? true));
            });
            webinars_cache_clear();
            json_response(['ok' => true]);
            return true;

        case 'features_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['features'] ?? null) ? $body['features'] : [];
            $features = [];
            foreach (settings_defaults()['features'] as $k => $_) {
                $features[$k] = !empty($in[$k]);
            }
            settings_update(function (array &$s) use ($features, $body): void {
                $s['features'] = $features;
                if (isset($body['show_past'])) {
                    $s['show_past'] = (bool) $body['show_past'];
                }
            });
            json_response(['ok' => true, 'features' => $features]);
            return true;

        case 'colfonts_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['col_fonts'] ?? null) ? $body['col_fonts'] : [];
            $cf = [];
            foreach (settings_defaults()['col_fonts'] as $k => $def) {
                $cf[$k] = max(10, min(28, (int) ($in[$k] ?? $def)));
            }
            settings_update(function (array &$s) use ($cf): void {
                $s['col_fonts'] = $cf;
            });
            json_response(['ok' => true, 'col_fonts' => $cf]);
            return true;

        case 'colwidths_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['col_widths'] ?? null) ? $body['col_widths'] : [];
            $cw = [];
            foreach (settings_defaults()['col_widths'] as $k => $def) {
                $v = (int) ($in[$k] ?? $def);
                $cw[$k] = $v <= 0 ? 0 : max(60, min(600, $v));
            }
            settings_update(function (array &$s) use ($cw): void {
                $s['col_widths'] = $cw;
            });
            json_response(['ok' => true, 'col_widths' => $cw]);
            return true;

        case 'view_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['view'] ?? null) ? $body['view'] : [];
            $v = [];
            settings_update(function (array &$s) use ($in, &$v): void {
                $v = $s['view'] ?? [];
                $dIn = $in['density'] ?? ($v['density'] ?? 'normal');
                $v['density'] = in_array($dIn, ['compact', 'normal', 'comfortable'], true) ? $dIn : ($v['density'] ?? 'normal');
                $tIn = $in['theme'] ?? ($v['theme'] ?? 'light');
                $v['theme'] = in_array($tIn, ['light', 'dark'], true) ? $tIn : ($v['theme'] ?? 'light');
                $v['start_hour'] = max(0, min(23, (int) ($in['start_hour'] ?? ($v['start_hour'] ?? 10))));
                $mIn = $in['mode'] ?? ($v['mode'] ?? 'table');
                $v['mode'] = in_array($mIn, ['table', 'cards'], true) ? $mIn : ($v['mode'] ?? 'table');
                $v['page_size'] = max(0, min(500, (int) ($in['page_size'] ?? ($v['page_size'] ?? 0))));
                $df = clean_str($in['date_format'] ?? ($v['date_format'] ?? 'D MMMM YYYY'), 40);
                $v['date_format'] = $df !== '' ? $df : 'D MMMM YYYY';
                $s['view'] = $v;
            });
            json_response(['ok' => true, 'view' => $v]);
            return true;

        case 'columns_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['columns'] ?? null) ? $body['columns'] : [];
            $allowed = ['date', 'speaker', 'timer', 'title', 'price', 'action'];
            $out = [];
            $seen = [];
            foreach ($in as $c) {
                $k = is_array($c) ? ($c['key'] ?? '') : '';
                if (!in_array($k, $allowed, true) || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $out[] = [
                    'key' => $k,
                    'label' => clean_str($c['label'] ?? $k, 60),
                    'visible' => !empty($c['visible']),
                ];
            }
            foreach ($allowed as $k) {
                if (!isset($seen[$k])) {
                    $out[] = ['key' => $k, 'label' => $k, 'visible' => false];
                }
            }
            settings_update(function (array &$s) use ($out): void {
                $s['columns'] = $out;
            });
            json_response(['ok' => true, 'columns' => $out]);
            return true;

        case 'fieldmap_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['field_map'] ?? null) ? $body['field_map'] : [];
            $out = [];
            foreach (CMK_WEBINAR_FIELDS as $k) {
                $out[$k] = clean_str($in[$k] ?? $k, 60) ?: $k;
            }
            settings_update(function (array &$s) use ($out): void {
                $s['field_map'] = $out;
            });
            webinars_cache_clear();
            json_response(['ok' => true, 'field_map' => $out]);
            return true;

        case 'catoverrides_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['cat_overrides'] ?? null) ? $body['cat_overrides'] : [];
            $out = [];
            foreach (category_keys() as $k) {
                if (!isset($in[$k]) || !is_array($in[$k])) {
                    continue;
                }
                $o = [];
                if (!empty($in[$k]['color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $in[$k]['color'])) {
                    $o['color'] = (string) $in[$k]['color'];
                }
                $lbl = clean_str($in[$k]['label'] ?? '', 40);
                if ($lbl !== '') {
                    $o['label'] = $lbl;
                }
                if ($o) {
                    $out[$k] = $o;
                }
            }
            settings_update(function (array &$s) use ($out): void {
                $s['cat_overrides'] = $out;
            });
            json_response(['ok' => true, 'cat_overrides' => $out]);
            return true;

        case 'presets_save':
            api_require_method($method, 'POST');
            require_admin();   // общие пресеты меняет только администратор
            $in = is_array($body['presets'] ?? null) ? $body['presets'] : [];
            $out = [];
            foreach (array_slice($in, 0, 30) as $p) {
                if (!is_array($p) || empty($p['name'])) {
                    continue;
                }
                $out[] = [
                    'name' => clean_str($p['name'], 40),
                    'period' => clean_str($p['period'] ?? 'all', 20),
                    'cat' => clean_str($p['cat'] ?? 'all', 40),
                    'search' => clean_str($p['search'] ?? '', 80),
                ];
            }
            settings_update(function (array &$s) use ($out): void {
                $s['presets'] = $out;
            });
            json_response(['ok' => true, 'presets' => $out]);
            return true;

        case 'retention_save':
            api_require_method($method, 'POST');
            require_admin();
            $in = is_array($body['log_retention'] ?? null) ? $body['log_retention'] : [];
            $r = [
                'enabled' => !empty($in['enabled']),
                'days' => max(0, min(3650, (int) ($in['days'] ?? 0))),
                'max_lines' => max(0, min(1000000, (int) ($in['max_lines'] ?? 0))),
            ];
            settings_update(function (array &$s) use ($r): void {
                $s['log_retention'] = $r;
            });
            json_response(['ok' => true]);
            return true;

        case 'logs_prune_now':
            api_require_method($method, 'POST');
            require_admin();
            $r = settings_get()['log_retention'] ?? [];
            $removed = log_prune_all((int) ($r['days'] ?? 0), (int) ($r['max_lines'] ?? 0));
            json_response(['ok' => true, 'removed' => $removed]);
            return true;

        case 'logs_clear':
            api_require_method($method, 'POST');
            require_admin();
            $files = ['login' => CMK_LOG_LOGIN, 'views' => CMK_LOG_VIEWS, 'mail' => CMK_LOG_MAIL];
            $type = (string) ($body['type'] ?? '');
            if (!isset($files[$type])) {
                json_response(['ok' => false, 'error' => 'Неизвестный тип журнала.'], 422);
            }
            log_clear($files[$type]);
            json_response(['ok' => true]);
            return true;

        case 'config_export':
            // GET: пароль SMTP никогда не выгружается; хеши паролей пользователей — только для администратора
            api_require_method($method, 'GET');
            require_admin();
            $settings = settings_get();
            $settings['smtp']['pass'] = '';
            $bundle = [
                'app' => BRAND_SHORT,
                'kind' => 'cmk-config-bundle',
                'version' => 2,
                'exported' => date('c'),
                'includes_smtp_password' => false,
                'settings' => $settings,
                'users' => users_all(),
                'webinars' => webinars_all(),
            ];
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="cmk-config-' . date('Y-m-d') . '.json"');
            header('Cache-Control: no-store');
            echo json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if (defined('CMK_TEST_MODE')) {
                return true;
            }
            exit;

        case 'config_import':
            api_require_method($method, 'POST');
            require_admin();
            return api_config_import($body);
    }
    return false;
}

/** Импорт конфигурации с проверкой каждого раздела. */
function api_config_import(array $b): bool
{
    $bundle = $b['bundle'] ?? null;
    $parts = is_array($b['parts'] ?? null) ? $b['parts'] : ['settings' => true, 'users' => true, 'webinars' => false];
    if (!is_array($bundle) || ($bundle['kind'] ?? '') !== 'cmk-config-bundle') {
        json_response(['ok' => false, 'error' => 'Файл не является конфигурацией ' . BRAND_SHORT . '.'], 422);
    }
    $applied = [];

    if (!empty($parts['settings']) && is_array($bundle['settings'] ?? null)) {
        $in = $bundle['settings'];
        $src = trim((string) ($in['source_url'] ?? ''));
        if ($src !== '' && source_url_error($src) !== null) {
            json_response(['ok' => false, 'error' => 'В файле некорректный адрес источника вебинаров.'], 422);
        }
        $in['source_url'] = $src;
        settings_update(function (array &$s) use ($in): void {
            $pass = (string) ($s['smtp']['pass'] ?? '');   // пароль SMTP из файла не импортируется
            $smtpIn = is_array($in['smtp'] ?? null) ? $in['smtp'] : [];
            $merged = settings_merge(array_merge($in, ['smtp' => array_merge($smtpIn, ['pass' => $pass])]));
            $s = $merged;
        });
        webinars_cache_clear();
        $applied[] = 'настройки';
    }

    if (!empty($parts['users']) && is_array($bundle['users'] ?? null)) {
        $clean = [];
        $logins = [];
        foreach ($bundle['users'] as $u) {
            if (!is_array($u) || !is_valid_login((string) ($u['login'] ?? '')) || in_array($u['login'], $logins, true)) {
                json_response(['ok' => false, 'error' => 'В файле есть некорректный или повторяющийся логин.'], 422);
            }
            $hash = (string) ($u['password_hash'] ?? '');
            if ($hash === '' || !str_starts_with($hash, '$2y$')) {
                json_response(['ok' => false, 'error' => 'У пользователя «' . $u['login'] . '» нет корректного пароля.'], 422);
            }
            $cats = category_normalize_user(is_array($u['categories'] ?? null) ? $u['categories'] : []);
            if ($cats === null) {
                $cats = [CMK_CAT_ALL];
            }
            $role = (($u['role'] ?? 'user') === 'admin') ? 'admin' : 'user';
            $exp = (string) ($u['expires'] ?? '');
            $email = (string) ($u['email'] ?? '');
            if ($email !== '' && !is_email($email)) {
                json_response(['ok' => false, 'error' => 'У пользователя «' . $u['login'] . '» некорректный email.'], 422);
            }
            $logins[] = $u['login'];
            $clean[] = [
                'login' => $u['login'], 'password_hash' => $hash, 'role' => $role,
                'org' => clean_str($u['org'] ?? '', 200), 'email' => $email,
                'categories' => $cats, 'expires' => ($exp !== '' && norm_date($exp) !== null) ? norm_date($exp) : '',
                'active' => ($u['active'] ?? true) !== false, 'session_epoch' => (int) ($u['session_epoch'] ?? 0) + 1,
            ];
        }
        $hasActiveAdmin = false;
        foreach ($clean as $u) {
            if ($u['role'] === 'admin' && $u['active']) {
                $hasActiveAdmin = true;
            }
        }
        if (!$hasActiveAdmin) {
            json_response(['ok' => false, 'error' => 'В импортируемых пользователях нет ни одного активного администратора — импорт отменён.'], 422);
        }
        users_update(function (array &$users) use ($clean): void {
            $users = $clean;   // полная замена; сессии сбрасываются через session_epoch
        });
        $applied[] = 'пользователи (' . count($clean) . ')';
    }

    if (!empty($parts['webinars']) && is_array($bundle['webinars'] ?? null)) {
        $list = array_values(array_filter($bundle['webinars'], 'is_array'));
        store_write(WEBINARS_FILE, ['webinars' => $list]);
        $applied[] = 'вебинары (' . count($list) . ')';
    }

    if (!$applied) {
        json_response(['ok' => false, 'error' => 'Нечего импортировать — выберите разделы.'], 422);
    }
    json_response(['ok' => true, 'applied' => $applied]);
    return true;
}
