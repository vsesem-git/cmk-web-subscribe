<?php
/**
 * Серверные лимиты (защита от перебора и массовых рассылок).
 *
 * Счётчики хранятся в файле DATA_DIR/ratelimit.json и ключуются по области
 * и значению (логин, IP, пользователь). Смена cookie или сессии их не обнуляет.
 */

declare(strict_types=1);

/** Ключ счётчика: хеш, чтобы в файле не хранились логины и IP в открытом виде. */
function rl_key(string $scope, string $value): string
{
    return hash('sha256', $scope . '|' . mb_strtolower($value, 'UTF-8'));
}

/** Текущее число попаданий в окне (без изменения счётчика). */
function rl_count(string $scope, string $value, int $window): int
{
    $key = rl_key($scope, $value);
    $data = store_read(RATELIMIT_FILE, []);
    $entry = $data[$key] ?? null;
    if (!is_array($entry) || (int) ($entry['reset'] ?? 0) <= time()) {
        return 0;
    }
    return (int) ($entry['n'] ?? 0);
}

/** Зарегистрировать попадание. Возвращает новое число попаданий в окне. */
function rl_hit(string $scope, string $value, int $window): int
{
    $key = rl_key($scope, $value);
    $now = time();
    return (int) store_update(RATELIMIT_FILE, [], function (array &$data) use ($key, $now, $window): int {
        // чистим истёкшие записи, чтобы файл не рос бесконечно
        foreach ($data as $k => $entry) {
            if (!is_array($entry) || (int) ($entry['reset'] ?? 0) <= $now) {
                unset($data[$k]);
            }
        }
        $entry = $data[$key] ?? ['n' => 0, 'reset' => $now + $window];
        $entry['n'] = (int) $entry['n'] + 1;
        $data[$key] = $entry;
        return $entry['n'];
    });
}

/** Сбросить счётчик (например, после успешного входа). */
function rl_reset(string $scope, string $value): void
{
    $key = rl_key($scope, $value);
    store_update(RATELIMIT_FILE, [], function (array &$data) use ($key): void {
        unset($data[$key]);
    });
}

/** Заблокирован ли ключ (число попаданий достигло лимита). */
function rl_blocked(string $scope, string $value, int $max, int $window): bool
{
    return rl_count($scope, $value, $window) >= $max;
}
