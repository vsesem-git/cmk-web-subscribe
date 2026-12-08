<?php
/**
 * ЦМК — Вебинары для подписчиков. Конфигурация по умолчанию.
 *
 * Этот файл лежит ВНЕ веб-корня (веб-корень — каталог public/).
 * Переопределения (в т.ч. секреты и пути) задавайте в config.local.php рядом
 * с этим файлом — он не хранится в git. Пример — config.local.example.php.
 *
 * Переменная окружения CMK_DATA_DIR переопределяет каталог данных (по умолчанию data/).
 */

declare(strict_types=1);

if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

/** Определяет константу, только если её не задал config.local.php. */
function cmk_define(string $name, $value): void
{
    if (!defined($name)) {
        define($name, $value);
    }
}

// --- Пути ---
cmk_define('BASE_DIR', __DIR__);
cmk_define('PUBLIC_DIR', BASE_DIR . '/public');
cmk_define('SRC_DIR', BASE_DIR . '/src');
$envData = getenv('CMK_DATA_DIR');
cmk_define('DATA_DIR', is_string($envData) && $envData !== '' ? rtrim($envData, '/') : BASE_DIR . '/data');
cmk_define('LOG_DIR', DATA_DIR . '/logs');
cmk_define('USERS_FILE', DATA_DIR . '/users.json');
cmk_define('WEBINARS_FILE', DATA_DIR . '/webinars.json');
cmk_define('SETTINGS_FILE', DATA_DIR . '/settings.json');
cmk_define('RATELIMIT_FILE', DATA_DIR . '/ratelimit.json');
cmk_define('WEBINARS_CACHE_FILE', DATA_DIR . '/cache/webinars.json');

// --- Файлы логов (JSON Lines) ---
cmk_define('CMK_LOG_LOGIN', LOG_DIR . '/login.jsonl');   // входы пользователей
cmk_define('CMK_LOG_VIEWS', LOG_DIR . '/views.jsonl');   // просмотры вебинаров
cmk_define('CMK_LOG_MAIL', LOG_DIR . '/mail.jsonl');     // отправленные письма

// --- Кабинет вебинара (ссылки в письмах) ---
cmk_define('CABINET_BASE', 'https://edu.vsesem.ru/webinar/');

// --- Кэш внешнего источника вебинаров (сек). 0 = без кэша. ---
cmk_define('WEBINARS_CACHE_TTL', 30);

// --- Бренд ---
cmk_define('BRAND_SHORT', 'ЦМК');
cmk_define('BRAND_FULL', 'Центр межрегиональных коммуникаций');
cmk_define('MAIL_FROM_NAME', 'ЦМК-Подписка');

// --- Часовой пояс ---
cmk_define('APP_TIMEZONE', 'Europe/Moscow');

// --- Длительность показа статуса «Идёт сейчас» после старта (часы) ---
cmk_define('LIVE_WINDOW_HOURS', 4);

// --- Лимиты (защита от перебора и массовых рассылок) ---
cmk_define('LIMIT_LOGIN_PER_LOGIN', 5);       // неудачных входов на логин
cmk_define('LIMIT_LOGIN_PER_IP', 30);         // неудачных входов с IP
cmk_define('LIMIT_LOGIN_WINDOW', 900);        // окно, сек (15 минут)
cmk_define('LIMIT_MAIL_PER_USER', 20);        // писем на пользователя
cmk_define('LIMIT_MAIL_WINDOW', 3600);        // окно, сек (1 час)
cmk_define('LIMIT_MAIL_PER_IP', 100);         // писем с IP
cmk_define('LIMIT_SMTP_TEST', 5);             // проверок SMTP
cmk_define('LIMIT_SMTP_TEST_WINDOW', 300);

date_default_timezone_set(APP_TIMEZONE);
