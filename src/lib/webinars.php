<?php
/**
 * Вебинары: локальный файл или внешний источник (с кэшем и защитой от SSRF).
 */

declare(strict_types=1);

/** Канонические поля вебинара (см. settings.field_map). */
const CMK_WEBINAR_FIELDS = ['id', 'date', 'time', 'speaker', 'title', 'price', 'direction',
    'link_participant', 'link_recording'];

/**
 * Проверка адреса внешнего источника. Возвращает текст ошибки или null.
 * Разрешён только https; хост не должен указывать на внутренние/зарезервированные адреса.
 */
function source_url_error(string $url): ?string
{
    $p = parse_url($url);
    if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) {
        return 'Адрес источника должен начинаться с https:// и содержать хост.';
    }
    if (isset($p['user']) || isset($p['pass'])) {
        return 'Адрес источника не должен содержать логин и пароль.';
    }
    $ip = source_resolve_public_ip((string) $p['host']);
    return $ip === null ? 'Источник указывает на внутренний или недоступный адрес — запрещено.' : null;
}

/** Публичный IPv4 хоста (или null). Все найденные адреса должны быть публичными. */
function source_resolve_public_ip(string $host): ?string
{
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if ($ips === []) {
        return null;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
    }
    return $ips[0];
}

/** Скачать JSON по https (без редиректов, с закреплением проверенного IP). null при ошибке. */
function fetch_remote(string $url): ?string
{
    if (!function_exists('curl_init') || source_url_error($url) !== null) {
        return null;
    }
    $p = parse_url($url);
    $ip = source_resolve_public_ip((string) $p['host']);
    $port = (int) ($p['port'] ?? 443);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,                 // без редиректов на внутренние адреса
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_MAXFILESIZE_LARGE => 10 * 1024 * 1024,
        CURLOPT_RESOLVE => [$p['host'] . ':' . $port . ':' . $ip],   // защита от DNS-rebinding
        CURLOPT_USERAGENT => BRAND_SHORT . '-webinars/2.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($body !== false && $code >= 200 && $code < 300) ? (string) $body : null;
}

/** Сырой список вебинаров из источника (с кэшем) или null. */
function webinars_from_source(string $url): ?array
{
    $cache = WEBINARS_CACHE_FILE;
    $ttl = (int) WEBINARS_CACHE_TTL;
    if ($ttl > 0 && is_file($cache) && (time() - (int) filemtime($cache)) < $ttl) {
        $cached = json_decode((string) file_get_contents($cache), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $raw = fetch_remote($url);
    if ($raw === null) {
        // источник недоступен — отдаём последний удачный ответ, если он есть
        if (is_file($cache)) {
            $cached = json_decode((string) file_get_contents($cache), true);
            return is_array($cached) ? $cached : null;
        }
        return null;
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        return null;
    }
    $list = isset($d['webinars']) ? $d['webinars'] : $d;
    if (!is_array($list)) {
        return null;
    }
    $dir = dirname($cache);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($list, JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $cache);
    }
    return $list;
}

/** Принудительно сбросить кэш внешнего источника. */
function webinars_cache_clear(): void
{
    if (is_file(WEBINARS_CACHE_FILE)) {
        @unlink(WEBINARS_CACHE_FILE);
    }
}

/** Привести запись к каноническим полям через field_map и добавить категорию. */
function webinar_normalize(array $w, array $fmap): array
{
    $out = $w;
    foreach ($fmap as $canon => $srcKey) {
        if (is_string($srcKey) && $srcKey !== '' && $srcKey !== $canon && array_key_exists($srcKey, $w)) {
            $out[$canon] = $w[$srcKey];
        }
    }
    $out['id'] = (string) ($out['id'] ?? '');
    $out['category'] = category_of_direction(isset($out['direction']) ? (string) $out['direction'] : '');
    return $out;
}

/** Все вебинары (нормализованные). Источник — из настроек, при его недоступности — локальный файл. */
function webinars_all(): array
{
    $s = settings_get();
    $url = trim((string) ($s['source_url'] ?? ''));
    $list = null;
    if ($url !== '') {
        $list = webinars_from_source($url);
    }
    if ($list === null) {
        $d = store_read(WEBINARS_FILE, []);
        $list = isset($d['webinars']) && is_array($d['webinars']) ? $d['webinars'] : $d;
    }
    $fmap = $s['field_map'] ?? [];
    $out = [];
    foreach ($list as $w) {
        if (is_array($w)) {
            $out[] = webinar_normalize($w, $fmap);
        }
    }
    return $out;
}

/** Вебинар по id (нормализованный) или null. */
function webinar_find(mixed $id): ?array
{
    $needle = (string) $id;
    if ($needle === '') {
        return null;
    }
    foreach (webinars_all() as $w) {
        if ($w['id'] === $needle) {
            return $w;
        }
    }
    return null;
}

/** Список вебинаров, доступных пользователю, в клиентском представлении. */
function webinars_for_user(?array $u): array
{
    $out = [];
    foreach (webinars_all() as $w) {
        if (user_can_see_webinar($u, $w)) {
            $out[] = webinar_for_client($w, true);
        }
    }
    return $out;
}
