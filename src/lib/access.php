<?php
/**
 * Правила доступа к вебинарам. Единое место: всё, что касается прав, проверяется здесь,
 * а не в браузере (пункт 3.1 отчёта).
 *
 * Вебинар доступен, если пользователь:
 *   — администратор, или
 *   — с активной (не истёкшей) подпиской и его направления включают «all» или категорию вебинара.
 */

declare(strict_types=1);

/** Можно ли пользователю видеть вебинар (список, ссылки, просмотр, письмо). */
function user_can_see_webinar(?array $u, array $w): bool
{
    if ($u === null) {
        return false;
    }
    $state = user_access_state($u);
    if ($state === 'admin') {
        return true;
    }
    if ($state === 'expired') {
        return false;
    }
    $cats = is_array($u['categories'] ?? null) ? $u['categories'] : [];
    if (in_array(CMK_CAT_ALL, $cats, true)) {
        return true;
    }
    return in_array((string) ($w['category'] ?? 'other'), $cats, true);
}

/**
 * Представление вебинара для клиента.
 * Ссылки отдаются только если вебинар доступен пользователю; небезопасные ссылки (не http/https) отбрасываются.
 */
function webinar_for_client(array $w, bool $canAccess): array
{
    $out = [
        'id' => $w['id'] ?? '',
        'date' => (string) ($w['date'] ?? ''),
        'time' => (string) ($w['time'] ?? ''),
        'speaker' => (string) ($w['speaker'] ?? ''),
        'title' => (string) ($w['title'] ?? ''),
        'price' => $w['price'] ?? 0,
        'direction' => (string) ($w['direction'] ?? ''),
        'category' => (string) ($w['category'] ?? 'other'),
        'has_recording' => false,
        'link_participant' => '',
        'link_recording' => '',
    ];
    if ($canAccess) {
        $lp = (string) ($w['link_participant'] ?? '');
        $lr = (string) ($w['link_recording'] ?? '');
        $out['link_participant'] = is_safe_http_url($lp) ? $lp : '';
        $out['link_recording'] = is_safe_http_url($lr) ? $lr : '';
        $out['has_recording'] = $out['link_recording'] !== '';
    }
    return $out;
}
