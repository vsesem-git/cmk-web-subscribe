<?php
/**
 * Общая инициализация: конфигурация, библиотеки, часовой пояс.
 * Подключается из public/index.php и public/api/index.php.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

foreach ([
    'lib/http.php',
    'lib/validate.php',
    'lib/storage.php',
    'lib/ratelimit.php',
    'lib/security.php',
    'lib/categories.php',
    'lib/users.php',
    'lib/access.php',
    'lib/logs.php',
    'lib/webinars.php',
    'lib/email_templates.php',
    'lib/mailer.php',
    'api/router.php',
    'api/core.php',
    'api/users.php',
    'api/settings.php',
    'api/mail.php',
    'api/logs.php',
] as $rel) {
    require_once SRC_DIR . '/' . $rel;
}
