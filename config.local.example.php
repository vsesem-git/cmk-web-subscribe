<?php
/**
 * Пример локальной конфигурации. Скопируйте в config.local.php (он не хранится в git)
 * и задайте только то, что нужно переопределить. Все константы задаются через cmk_define,
 * поэтому значения отсюда имеют приоритет над config.php.
 */

declare(strict_types=1);

// Каталог данных (вне веб-корня public/). По умолчанию: <корень>/data
// Каталог данных задаётся константой или переменной окружения CMK_DATA_DIR
// (константа DATA_DIR задаётся в config.php через cmk_define — переопределите её здесь при необходимости)
// define('DATA_DIR', '/var/lib/cmk-data');

// Доверять заголовку X-Forwarded-For (только если перед приложением стоит свой прокси)
// define('CMK_TRUST_PROXY', true);

// Адрес кабинета, куда ведут ссылки в письмах
// define('CABINET_BASE', 'https://edu.example.ru/webinar/');

// Лимиты (см. config.php): пример ужесточения
// define('LIMIT_LOGIN_PER_LOGIN', 5);
// define('LIMIT_MAIL_PER_USER', 20);
