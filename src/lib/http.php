<?php
/**
 * HTTP-утилиты: ответы JSON, вход тела запроса, экранирование, пути и ассеты.
 */

declare(strict_types=1);

/**
 * Исключение, которым завершается обработка API в тестах (вместо exit).
 * В боевом режиме json_response() просто печатает ответ и завершает процесс.
 */
final class ApiHalt extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly array $payload)
    {
        parent::__construct('api halt');
    }
}

/** Экранирование для вывода в HTML. */
function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** Универсальный JSON-ответ и завершение. */
function json_response(array $data, int $code = 200): never
{
    if (defined('CMK_TEST_MODE')) {
        throw new ApiHalt($code, $data);
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Максимальный размер тела JSON-запроса (защита от перегрузки памяти). */
const CMK_MAX_BODY_BYTES = 5 * 1024 * 1024;

/** Прочитать JSON тела запроса (массив; при ошибке — пустой массив). */
function read_json_body(): array
{
    $raw = $GLOBALS['__raw_body'] ?? file_get_contents('php://input');
    if (!is_string($raw)) {
        return [];
    }
    if (strlen($raw) > CMK_MAX_BODY_BYTES) {
        json_response(['ok' => false, 'error' => 'Слишком большой запрос.'], 413);
    }
    $data = json_decode($raw === '' ? '[]' : $raw, true);
    return is_array($data) ? $data : [];
}

/** Базовый путь приложения (работает в корне домена и в подпапке). */
function app_base_path(): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    $dir = str_replace('\\', '/', dirname($script));
    // запросы из /api/ и из /api/index.php поднимаются на уровень выше
    if (substr($dir, -4) === '/api') {
        $dir = substr($dir, 0, -4);
    }
    $dir = rtrim($dir, '/') . '/';
    return $dir === '//' ? '/' : $dir;
}

/**
 * Ссылка на статический файл из public/ с версией по mtime.
 * Относительный путь (без ведущего «/») — работает в любой подпапке.
 */
function asset(string $relPath): string
{
    static $cache = [];
    $rel = ltrim($relPath, '/');
    if (!isset($cache[$rel])) {
        $mtime = @filemtime(PUBLIC_DIR . '/' . $rel);
        $cache[$rel] = $rel . ($mtime ? '?v=' . $mtime : '');
    }
    return $cache[$rel];
}
