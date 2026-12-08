<?php
/**
 * Хранилище на JSON-файлах.
 *
 * Чтение — без блокировки (запись атомарная: tmp + rename).
 * Изменение — store_update(): эксклюзивная блокировка на время всей операции
 * «прочитать → изменить → записать», чтобы параллельные запросы не теряли данные.
 */

declare(strict_types=1);

/** Прочитать JSON-файл как массив; при отсутствии или ошибке — значение по умолчанию. */
function store_read(string $file, array $default = []): array
{
    if (!is_file($file)) {
        return $default;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : $default;
}

/** Атомарная запись JSON (tmp-файл + rename). */
function store_write(string $file, array $data): bool
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json) === false) {
        return false;
    }
    @chmod($tmp, 0640);
    return rename($tmp, $file);
}

/**
 * Изменить JSON-файл под блокировкой.
 * $fn получает данные по ссылке; если она выбрасывает исключение (в т.ч. ApiHalt),
 * запись не производится. Возвращает то, что вернула $fn.
 */
function store_update(string $file, array $default, callable $fn): mixed
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Не удалось открыть файл блокировки: ' . $file);
    }
    try {
        flock($lock, LOCK_EX);
        $data = store_read($file, $default);
        $result = $fn($data);
        store_write($file, $data);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/* ---------- Настройки ---------- */

/** Значения по умолчанию (чтобы новые ключи появлялись у старых конфигураций). */
function settings_defaults(): array
{
    return [
        'smtp' => [
            'host' => '', 'port' => 465, 'secure' => 'ssl',
            'user' => '', 'pass' => '', 'from_email' => '', 'from_name' => MAIL_FROM_NAME,
        ],
        'source_url' => '',
        'show_past' => true,
        'features' => [
            'log_login' => true,
            'log_views' => true,
            'log_mail' => true,
            'btn_access' => true,
            'btn_invite' => true,
            'my_views' => true,
            'timer' => true,
            'viewed_badge' => true,
            'expiry_warn' => true,
        ],
        'log_retention' => [
            'enabled' => true,
            'days' => 180,
            'max_lines' => 20000,
        ],
        'col_fonts' => ['date' => 15, 'speaker' => 15, 'timer' => 14, 'title' => 16, 'price' => 15],
        'col_widths' => ['date' => 118, 'speaker' => 140, 'timer' => 110, 'title' => 0, 'price' => 130, 'action' => 240],
        'view' => [
            'density' => 'normal',
            'theme' => 'light',
            'start_hour' => 10,
            'mode' => 'table',
            'page_size' => 0,
            'date_format' => 'D MMMM YYYY',
        ],
        'columns' => [
            ['key' => 'date', 'label' => 'Дата', 'visible' => true],
            ['key' => 'speaker', 'label' => 'Лектор', 'visible' => true],
            ['key' => 'timer', 'label' => 'До начала', 'visible' => true],
            ['key' => 'title', 'label' => 'Тема', 'visible' => true],
            ['key' => 'price', 'label' => 'Цена без подписки', 'visible' => true],
            ['key' => 'action', 'label' => 'Действия', 'visible' => true],
        ],
        'field_map' => [
            'date' => 'date', 'speaker' => 'speaker', 'title' => 'title', 'price' => 'price',
            'direction' => 'direction', 'link_participant' => 'link_participant',
            'link_recording' => 'link_recording', 'time' => 'time', 'id' => 'id',
        ],
        'cat_overrides' => [],
        'presets' => [],
    ];
}

/**
 * Слияние сохранённых настроек с умолчаниями. Списки (columns, presets) берутся
 * целиком из сохранённых данных — иначе array_replace_recursive подмешает
 * элементы по умолчанию по индексу.
 */
function settings_merge(array $raw): array
{
    $merged = array_replace_recursive(settings_defaults(), $raw);
    foreach (['columns', 'presets'] as $listKey) {
        if (isset($raw[$listKey]) && is_array($raw[$listKey])) {
            $merged[$listKey] = array_values($raw[$listKey]);
        }
    }
    return $merged;
}

/** Настройки, слитые с умолчаниями. */
function settings_get(): array
{
    return settings_merge(store_read(SETTINGS_FILE, []));
}

/** Изменить настройки под блокировкой: $fn получает массив настроек по ссылке. */
function settings_update(callable $fn): mixed
{
    return store_update(SETTINGS_FILE, [], function (array &$raw) use ($fn) {
        $merged = settings_merge($raw);
        $result = $fn($merged);
        $raw = $merged;
        return $result;
    });
}

/** Быстрая проверка, включена ли функция. */
function feature_on(string $key): bool
{
    $s = settings_get();
    return !empty($s['features'][$key]);
}
