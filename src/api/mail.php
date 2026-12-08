<?php
/**
 * Отправка писем: доступ к вебинару и приглашение.
 *
 * Политика (проверяется на сервере):
 *  - администратор: «доступ» и «приглашение» на любой корректный email;
 *  - обычный пользователь: только «доступ», только на email из своего профиля,
 *    только по вебинарам, которые ему доступны.
 * Лимиты: на пользователя и на IP (см. LIMIT_MAIL_* в config.php).
 */

declare(strict_types=1);

/**
 * Проверка права на письмо. Возвращает [код, текст ошибки] или null, если разрешено.
 */
function mail_policy(array $user, string $type, ?array $w, ?string $to): ?array
{
    if (!in_array($type, ['access', 'invite'], true)) {
        return [422, 'Неизвестный тип письма.'];
    }
    $feature = $type === 'access' ? 'btn_access' : 'btn_invite';
    if (!feature_on($feature)) {
        return [403, $type === 'access' ? 'Отправка доступа отключена администратором.' : 'Отправка приглашений отключена администратором.'];
    }
    if (($user['role'] ?? '') === 'admin') {
        return null;
    }
    if ($type !== 'access') {
        return [403, 'Приглашения отправляет администратор.'];
    }
    if ($w === null || !user_can_see_webinar($user, $w)) {
        return [404, 'Вебинар не найден.'];
    }
    if ($to === null) {
        return null;   // предпросмотр: адрес получателя не проверяем
    }
    $own = mb_strtolower(trim((string) ($user['email'] ?? '')), 'UTF-8');
    if ($own === '') {
        return [403, 'Укажите email в профиле, чтобы получить доступ к вебинару.'];
    }
    if (mb_strtolower($to, 'UTF-8') !== $own) {
        return [403, 'Доступ можно отправить только на email из вашего профиля.'];
    }
    return null;
}

/** Тело письма и тема по типу. */
function mail_build(string $type, array $w): array
{
    return $type === 'access'
        ? [build_access_email($w), subject_access($w)]
        : [build_invite_email($w), subject_invite($w)];
}

function api_mail(string $action, string $method, array $body): bool
{
    switch ($action) {
        case 'mail_preview':
            api_require_method($method, 'POST');
            $user = require_login();
            $type = (string) ($body['type'] ?? 'invite');
            $w = webinar_find($body['webinar_id'] ?? null);
            if ($w !== null && ($user['role'] ?? '') !== 'admin' && !user_can_see_webinar($user, $w)) {
                $w = null;
            }
            if ($w === null) {
                json_response(['ok' => false, 'error' => 'Вебинар не найден.'], 404);
            }
            $deny = mail_policy($user, $type, $w, null);
            if ($deny !== null) {
                json_response(['ok' => false, 'error' => $deny[1]], $deny[0]);
            }
            [$html, $subject] = mail_build($type, $w);
            json_response(['ok' => true, 'html' => $html, 'subject' => $subject]);
            return true;

        case 'mail_send':
            api_require_method($method, 'POST');
            $user = require_login();
            $type = (string) ($body['type'] ?? 'invite');
            $to = clean_str($body['email'] ?? '', 254);
            if (!is_email($to)) {
                json_response(['ok' => false, 'error' => 'Некорректный email получателя.'], 422);
            }
            $w = webinar_find($body['webinar_id'] ?? null);
            if ($w !== null && ($user['role'] ?? '') !== 'admin' && !user_can_see_webinar($user, $w)) {
                $w = null;
            }
            $deny = mail_policy($user, $type, $w, $to);
            if ($deny !== null) {
                json_response(['ok' => false, 'error' => $deny[1]], $deny[0]);
            }

            $login = (string) $user['login'];
            if (rl_blocked('mail-user', $login, LIMIT_MAIL_PER_USER, LIMIT_MAIL_WINDOW)
                || rl_blocked('mail-ip', client_ip(), LIMIT_MAIL_PER_IP, LIMIT_MAIL_WINDOW)) {
                json_response(['ok' => false, 'error' => 'Слишком много отправок. Повторите позже.'], 429);
            }
            // попытка учитывается до отправки: повторные запросы не обходят лимит
            rl_hit('mail-user', $login, LIMIT_MAIL_WINDOW);
            rl_hit('mail-ip', client_ip(), LIMIT_MAIL_WINDOW);

            [$html, $subject] = mail_build($type, $w);
            $res = send_mail($to, $subject, $html);
            log_mail($login, $to, $type, $subject, $res['ok'], $res['detail']);
            if (!$res['ok']) {
                json_response(['ok' => false, 'error' => $res['error']], 502);
            }
            json_response(['ok' => true]);
            return true;
    }
    return false;
}
