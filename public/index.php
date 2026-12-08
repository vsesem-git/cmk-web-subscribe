<?php
/**
 * Веб-корень приложения. Сюда попадают все запросы (см. .htaccess-альтернативу:
 * nginx/Apache должны направлять всё в этот файл, а каталоги вне public/ не отдавать).
 *
 * Отдаём только:
 *   /              — страница приложения;
 *   /api/...       — обрабатывается public/api/index.php;
 *   /assets/<файл> — только файлы из белого списка.
 * Всё остальное — 404.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) ? rawurldecode($requestPath) : '/';

// Статика: белый список имён и MIME-типов.
if (str_starts_with($requestPath, '/assets/')) {
    $name = basename($requestPath);
    $allowed = [
        'app.css' => 'text/css; charset=utf-8',
        'app.js' => 'application/javascript; charset=utf-8',
        'golos-cyrillic.woff2' => 'font/woff2',
        'golos-latin.woff2' => 'font/woff2',
        'logo.svg' => 'image/svg+xml',
        'hero.svg' => 'image/svg+xml',
    ];
    $file = PUBLIC_DIR . '/assets/' . $name;
    if (isset($allowed[$name]) && $name === substr($requestPath, strlen('/assets/')) && is_file($file)) {
        header('Content-Type: ' . $allowed[$name]);
        header('Content-Length: ' . (string) filesize($file));
        header('Cache-Control: public, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        exit;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo 'Not Found';
    exit;
}

// API: отдельный диспетчер.
if ($requestPath === '/api' || str_starts_with($requestPath, '/api/')) {
    require __DIR__ . '/api/index.php';
    exit;
}

// Страница приложения. Любой другой путь — 404 (не главная страница с кодом 200).
$isIndex = $requestPath === '/' || $requestPath === '/index.php';
if (!$isIndex) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    exit;
}

send_security_headers();
session_boot();
require SRC_DIR . '/templates/page.php';
