<?php
/**
 * Проверки и нормализация входных данных.
 */

declare(strict_types=1);

/** Валидный email. */
function is_email(string $e): bool
{
    return $e !== '' && strlen($e) <= 254 && (bool) filter_var($e, FILTER_VALIDATE_EMAIL);
}

/** Дата ДД.ММ.ГГГГ или ГГГГ-ММ-ДД → ГГГГ-ММ-ДД или null. */
function norm_date(string $s): ?string
{
    $s = trim($s);
    if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $s, $m)) {
        [, $d, $mo, $y] = $m;
    } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        [, $y, $mo, $d] = $m;
    } else {
        return null;
    }
    if (!checkdate((int) $mo, (int) $d, (int) $y)) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', (int) $y, (int) $mo, (int) $d);
}

/** Логин: 3–20 символов, буквы (латиница/кириллица), цифры, «_». */
function is_valid_login(string $login): bool
{
    return (bool) preg_match('/^[A-Za-zА-Яа-яЁё0-9_]{3,20}$/u', $login);
}

/** Ссылка, безопасная для href: только http(s) с хостом. */
function is_safe_http_url(string $url): bool
{
    if ($url === '' || strlen($url) > 2048) {
        return false;
    }
    $p = parse_url($url);
    return is_array($p)
        && isset($p['scheme'], $p['host'])
        && in_array(strtolower($p['scheme']), ['http', 'https'], true);
}

/** Ограничить строку по длине, убрать пробелы по краям. */
function clean_str($v, int $max): string
{
    $s = is_scalar($v) ? trim((string) $v) : '';
    return mb_substr($s, 0, $max, 'UTF-8');
}
