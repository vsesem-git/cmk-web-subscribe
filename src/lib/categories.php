<?php
/**
 * Реестр направлений (категорий). Единственный источник правды:
 * сервер определяет направление вебинара и выдаёт список клиенту через /api me.
 *
 * Ключи — латиница (хранятся в users.json и settings.json).
 * В поле direction вебинара допустимы ключ, подпись и любой из синонимов ниже.
 * Неизвестное или пустое значение → «other» (ПРОЧЕЕ).
 */

declare(strict_types=1);

const CMK_CATEGORIES = [
    'zhkh'    => ['label' => 'ЖКХ',           'color' => '#1f5f4b', 'aliases' => ['жкх']],
    'zdrav'   => ['label' => 'ЗДРАВ',         'color' => '#2d7a5c', 'aliases' => ['здрав', 'здравоохранение', 'медицина']],
    'electro' => ['label' => 'ЭЛЕКТРО',       'color' => '#4b7a1e', 'aliases' => ['электро', 'электроэнергетика', 'энергетика', 'энерго', 'energy']],
    'eco'     => ['label' => 'ЭКОЛОГИЯ',      'color' => '#15803d', 'aliases' => ['экология', 'эко', 'ecology']],
    'build'   => ['label' => 'СТРОИТЕЛЬСТВО', 'color' => '#3d6b3a', 'aliases' => ['строительство', 'строй']],
    'land'    => ['label' => 'ЗЕМЛЯ',         'color' => '#6a7d2a', 'aliases' => ['земля']],
    'goz'     => ['label' => 'ГОЗ',           'color' => '#0f5a57', 'aliases' => ['гоз', 'госрегулирование', 'госзакупки', 'гособоронзаказ']],
    'gas'     => ['label' => 'ГАЗ',           'color' => '#0b6e7a', 'aliases' => ['газ', 'газоснабжение', 'gas']],
    'other'   => ['label' => 'ПРОЧЕЕ',        'color' => '#5b6b63', 'aliases' => ['прочее', 'other']],
];

/** Значение подписки «все направления» (в users.json.categories). */
const CMK_CAT_ALL = 'all';

/** Нижний регистр с поддержкой кириллицы. */
function cmk_lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

/** Все ключи направлений. */
function category_keys(): array
{
    return array_keys(CMK_CATEGORIES);
}

/** Допустимые значения поля categories пользователя: «all» и направления, кроме «other» (ПРОЧЕЕ). */
function category_user_values(): array
{
    return array_merge([CMK_CAT_ALL], array_values(array_diff(category_keys(), ['other'])));
}

/** Список для клиента: [{key,label,color}] с учётом переопределений из настроек. */
function category_list_for_client(array $overrides = []): array
{
    $out = [];
    foreach (CMK_CATEGORIES as $key => $meta) {
        $ov = is_array($overrides[$key] ?? null) ? $overrides[$key] : [];
        $out[] = [
            'key' => $key,
            'label' => (string) ($ov['label'] ?? $meta['label']),
            'color' => (string) ($ov['color'] ?? $meta['color']),
        ];
    }
    return $out;
}

/** Направление вебинара → ключ категории. */
function category_of_direction(?string $direction): string
{
    $v = cmk_lower(trim((string) $direction));
    if ($v === '') {
        return 'other';
    }
    if (isset(CMK_CATEGORIES[$v])) {
        return $v;
    }
    foreach (CMK_CATEGORIES as $key => $meta) {
        if (cmk_lower($meta['label']) === $v || in_array($v, $meta['aliases'], true)) {
            return $key;
        }
    }
    return 'other';
}

/**
 * Нормализация списка направлений пользователя.
 * Возвращает ['all'] при наличии «all»; иначе — только допустимые ключи.
 * Пустой результат → null (вызывающий код должен вернуть ошибку валидации).
 */
function category_normalize_user(array $cats): ?array
{
    $valid = category_user_values();
    $clean = [];
    foreach ($cats as $c) {
        if (is_string($c) && in_array($c, $valid, true) && !in_array($c, $clean, true)) {
            $clean[] = $c;
        }
    }
    if (in_array(CMK_CAT_ALL, $clean, true)) {
        return [CMK_CAT_ALL];
    }
    return $clean === [] ? null : $clean;
}

/**
 * Строгий разбор направления из ввода администратора (ключ, подпись или синоним).
 * Возвращает ключ или 'all'; неизвестное значение → null (в отличие от category_of_direction).
 */
function category_resolve_input(string $raw): ?string
{
    $v = cmk_lower(trim($raw));
    if ($v === CMK_CAT_ALL || $v === 'все' || $v === 'всё') {
        return CMK_CAT_ALL;
    }
    if (isset(CMK_CATEGORIES[$v])) {
        return $v;
    }
    foreach (CMK_CATEGORIES as $key => $meta) {
        if (cmk_lower($meta['label']) === $v || in_array($v, $meta['aliases'], true)) {
            return $key;
        }
    }
    return null;
}
