<?php
/**
 * Журналы в формате JSON Lines: входы, просмотры, письма.
 *
 * Запись и очистка выполняются под блокировкой файла .lock — очистка не теряет
 * строки, добавленные параллельно. Чтение потоковое, без обрезки по количеству
 * (агрегаты считаются по всему файлу).
 */

declare(strict_types=1);

/** Клиентский IP. За доверенным прокси — задайте CMK_TRUST_PROXY в config.local.php. */
function client_ip(): string
{
    if (defined('CMK_TRUST_PROXY') && CMK_TRUST_PROXY && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Добавить запись в журнал (под блокировкой). */
function log_append(string $file, array $entry): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0750, true);
    }
    $entry['ts'] = date('c');
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        return;
    }
    flock($lock, LOCK_EX);
    file_put_contents($file, $line, FILE_APPEND);
    flock($lock, LOCK_UN);
    fclose($lock);
}

/** Построчно обойти журнал, не загружая файл целиком. */
function log_each(string $file, callable $fn): void
{
    if (!is_file($file)) {
        return;
    }
    $fp = fopen($file, 'rb');
    if ($fp === false) {
        return;
    }
    while (($line = fgets($fp)) !== false) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (is_array($row)) {
            $fn($row);
        }
    }
    fclose($fp);
}

/** Все записи журнала (для экспорта и очистки). */
function log_read_all(string $file): array
{
    $out = [];
    log_each($file, function (array $r) use (&$out): void {
        $out[] = $r;
    });
    return $out;
}

/** Последние $n записей журнала (старые первыми). */
function log_tail(string $file, int $n): array
{
    $ring = [];
    log_each($file, function (array $r) use (&$ring, $n): void {
        $ring[] = $r;
        if (count($ring) > $n) {
            array_shift($ring);
        }
    });
    return $ring;
}

/** Количество записей, удовлетворяющих условию. */
function log_count(string $file, callable $where): int
{
    $n = 0;
    log_each($file, function (array $r) use (&$n, $where): void {
        if ($where($r)) {
            $n++;
        }
    });
    return $n;
}

/** Очистить один журнал по правилам: старше $days дней и/или больше $maxLines строк. */
function log_prune_file(string $file, int $days, int $maxLines): int
{
    if (!is_file($file)) {
        return 0;
    }
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        return 0;
    }
    flock($lock, LOCK_EX);
    try {
        $rows = log_read_all($file);
        $before = count($rows);
        if ($days > 0) {
            $cutoff = time() - $days * 86400;
            $rows = array_values(array_filter($rows, function (array $r) use ($cutoff): bool {
                $t = strtotime((string) ($r['ts'] ?? ''));
                return $t === false || $t >= $cutoff;
            }));
        }
        if ($maxLines > 0 && count($rows) > $maxLines) {
            $rows = array_slice($rows, -$maxLines);
        }
        $removed = $before - count($rows);
        if ($removed > 0) {
            $out = '';
            foreach ($rows as $r) {
                $out .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, $out);
            rename($tmp, $file);
        }
        return $removed;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Очистить все журналы. Возвращает [журнал => удалено]. */
function log_prune_all(int $days, int $maxLines): array
{
    return [
        'login' => log_prune_file(CMK_LOG_LOGIN, $days, $maxLines),
        'views' => log_prune_file(CMK_LOG_VIEWS, $days, $maxLines),
        'mail' => log_prune_file(CMK_LOG_MAIL, $days, $maxLines),
    ];
}

/** Ленивая авто-очистка: не чаще раза в сутки (метка в файле), без cron. */
function log_maybe_autoprune(): void
{
    $s = settings_get();
    $r = $s['log_retention'] ?? [];
    if (empty($r['enabled'])) {
        return;
    }
    $stamp = LOG_DIR . '/.last_prune';
    $last = is_file($stamp) ? (int) file_get_contents($stamp) : 0;
    if (time() - $last < 86400 || !is_dir(LOG_DIR)) {
        return;
    }
    file_put_contents($stamp, (string) time());
    log_prune_all((int) ($r['days'] ?? 0), (int) ($r['max_lines'] ?? 0));
}

/* ---- Событийные помощники (учитывают тумблеры функций) ---- */

function log_login(string $login, bool $ok, string $reason = ''): void
{
    if (!feature_on('log_login')) {
        return;
    }
    log_append(CMK_LOG_LOGIN, [
        'login' => $login, 'ok' => $ok, 'reason' => $reason,
        'ip' => client_ip(), 'ua' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
    ]);
}

function log_view(string $login, string $webinarId, string $title): void
{
    if (!feature_on('log_views')) {
        return;
    }
    log_append(CMK_LOG_VIEWS, [
        'login' => $login, 'webinar_id' => $webinarId, 'title' => $title,
        'type' => 'watch', 'ip' => client_ip(),
    ]);
}

function log_mail(string $byLogin, string $to, string $mailType, string $subject, bool $ok, string $error = ''): void
{
    if (!feature_on('log_mail')) {
        return;
    }
    log_append(CMK_LOG_MAIL, [
        'by' => $byLogin, 'to' => $to, 'mail_type' => $mailType,
        'subject' => $subject, 'ok' => $ok, 'error' => $error, 'ip' => client_ip(),
    ]);
}

/** Сводка просмотров пользователя: [{webinar_id,title,count,last}], новые сверху. */
function user_view_summary(string $login): array
{
    $agg = [];
    log_each(CMK_LOG_VIEWS, function (array $r) use ($login, &$agg): void {
        if (($r['login'] ?? '') !== $login) {
            return;
        }
        $id = (string) ($r['webinar_id'] ?? '');
        if (!isset($agg[$id])) {
            $agg[$id] = ['webinar_id' => $id, 'title' => (string) ($r['title'] ?? ''), 'count' => 0, 'last' => ''];
        }
        $agg[$id]['count']++;
        $ts = (string) ($r['ts'] ?? '');
        if ($ts > $agg[$id]['last']) {
            $agg[$id]['last'] = $ts;
        }
        if (!empty($r['title'])) {
            $agg[$id]['title'] = (string) $r['title'];
        }
    });
    $list = array_values($agg);
    usort($list, fn($a, $b) => strcmp($b['last'], $a['last']));
    return $list;
}

/**
 * Безопасная ячейка CSV: значения, начинающиеся с = + - @ (или табуляции/CR),
 * экранируются апострофом, чтобы Excel не выполнял их как формулы.
 */
function csv_safe(mixed $v): string
{
    $s = (string) $v;
    if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) {
        return "'" . $s;
    }
    return $s;
}

/** Полностью очистить журнал под блокировкой (та же блокировка, что у log_append). */
function log_clear(string $file): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0750, true);
    }
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        return;
    }
    flock($lock, LOCK_EX);
    file_put_contents($file, '');
    flock($lock, LOCK_UN);
    fclose($lock);
}
