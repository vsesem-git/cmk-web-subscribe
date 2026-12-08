<?php
/**
 * HTML-письма (совместимы с почтовыми клиентами: таблицы и inline-стили).
 *
 * Пароли пользователей хранятся только как хеши, поэтому в письма они не вставляются:
 * письмо содержит ссылку на вебинар и на личный кабинет.
 */

declare(strict_types=1);

const CMK_MAIL_GREEN = '#20543f';
const CMK_MAIL_GREEN_2 = '#2f6b52';
const CMK_MAIL_SOFT = '#e6f2ea';

/** Русская дата «01 января 2026 г.» из «2026-01-01». */
function ru_date(string $iso): string
{
    $months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа',
        'сентября', 'октября', 'ноября', 'декабря'];
    $t = strtotime($iso);
    if (!$t) {
        return $iso;
    }
    return date('d', $t) . ' ' . $months[(int) date('n', $t) - 1] . ' ' . date('Y', $t) . ' г.';
}

/** Тема письма доступа: «Дата Лектор - Тема». */
function subject_access(array $w): string
{
    return trim(ru_date((string) $w['date']) . ' ' . ($w['speaker'] ?? '') . ' - ' . ($w['title'] ?? ''));
}

/** Тема приглашения. */
function subject_invite(array $w): string
{
    return 'Приглашение на вебинар: ' . ($w['title'] ?? '');
}

/** Общая обёртка письма. */
function email_wrapper(string $inner): string
{
    $brand = h(BRAND_SHORT);
    $full = h(BRAND_FULL);
    return '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;padding:0;background:#f3f7f4;font-family:Arial,Helvetica,sans-serif;color:#15261d;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f7f4;padding:24px 0;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 18px rgba(16,44,30,.08);">'
        . '<tr><td style="background:linear-gradient(115deg,#0c2e22 0%,#1b4d39 58%,#20543f 100%);padding:26px 32px;">'
        . '<div style="color:#ffffff;font-size:20px;font-weight:800;letter-spacing:.5px;">' . $brand . '</div>'
        . '<div style="color:rgba(255,255,255,.85);font-size:12px;margin-top:2px;">' . $full . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:32px;">' . $inner . '</td></tr>'
        . '<tr><td style="padding:20px 32px;background:#f6faf7;border-top:1px solid #d5e3da;color:#5c6f63;font-size:12px;line-height:1.6;">'
        . 'Это письмо отправлено сервисом «' . h(MAIL_FROM_NAME) . '». ' . $full . '.<br>'
        . 'Если вы не запрашивали это письмо, просто проигнорируйте его.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** Кнопка (bulletproof). */
function email_button(string $url, string $text, string $bg = CMK_MAIL_GREEN): string
{
    $url = h($url);
    $text = h($text);
    return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0;"><tr>'
        . '<td style="border-radius:10px;background:' . $bg . ';">'
        . '<a href="' . $url . '" target="_blank" style="display:inline-block;padding:13px 26px;'
        . 'font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">'
        . $text . '</a></td></tr></table>';
}

/** Письмо с доступом к вебинару. */
function build_access_email(array $w): string
{
    $date = h(ru_date((string) $w['date']));
    $speaker = h((string) ($w['speaker'] ?? ''));
    $title = h((string) ($w['title'] ?? ''));
    $link = (string) ($w['link_participant'] ?? '');
    $cabinet = CABINET_BASE . rawurlencode((string) ($w['id'] ?? ''));

    $inner = '<h1 style="margin:0 0 8px;font-size:22px;color:#15261d;">Доступ к вебинару</h1>'
        . '<p style="margin:0 0 20px;font-size:15px;color:#5c6f63;">Здравствуйте! Ниже — данные для участия в вебинаре.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . CMK_MAIL_SOFT . ';border-radius:12px;padding:2px;margin-bottom:22px;">'
        . '<tr><td style="padding:18px 20px;">'
        . '<div style="font-size:13px;color:' . CMK_MAIL_GREEN . ';font-weight:700;text-transform:uppercase;letter-spacing:.5px;">' . $date . '</div>'
        . '<div style="font-size:18px;font-weight:800;color:#15261d;margin:6px 0 4px;line-height:1.3;">' . $title . '</div>'
        . '<div style="font-size:14px;color:' . CMK_MAIL_GREEN_2 . ';font-weight:600;">Лектор: ' . $speaker . '</div>'
        . '</td></tr></table>';

    if ($link !== '') {
        $inner .= email_button($link, 'Смотреть вебинар');
    }
    $inner .= email_button($cabinet, 'Личный кабинет', '#5d4037')
        . ($link !== '' ? '<p style="margin:18px 0 0;font-size:13px;color:#5c6f63;">Подробнее: <a href="' . h($link) . '" style="color:' . CMK_MAIL_GREEN . ';">' . h($link) . '</a></p>' : '');

    return email_wrapper($inner);
}

/** Письмо-приглашение на вебинар. */
function build_invite_email(array $w): string
{
    $date = h(ru_date((string) $w['date']));
    $speaker = h((string) ($w['speaker'] ?? ''));
    $title = h((string) ($w['title'] ?? ''));
    $link = (string) ($w['link_participant'] ?? '');
    $cabinet = CABINET_BASE . rawurlencode((string) ($w['id'] ?? ''));

    $inner = '<div style="display:inline-block;background:' . CMK_MAIL_SOFT . ';color:' . CMK_MAIL_GREEN . ';font-size:12px;font-weight:800;'
        . 'padding:6px 14px;border-radius:999px;letter-spacing:.5px;margin-bottom:14px;">ПРИГЛАШЕНИЕ НА ВЕБИНАР</div>'
        . '<h1 style="margin:0 0 12px;font-size:24px;line-height:1.25;color:#15261d;">Вы приглашены на вебинар</h1>'
        . '<p style="margin:0 0 22px;font-size:16px;line-height:1.6;color:#15261d;">'
        . 'Приглашаем вас принять участие в вебинаре <b>' . $date . '</b>.<br>'
        . 'Лектор: <b>' . $speaker . '</b>.'
        . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid #c3dccb;border-radius:14px;margin-bottom:24px;">'
        . '<tr><td style="padding:22px 24px;">'
        . '<div style="font-size:13px;color:' . CMK_MAIL_GREEN . ';font-weight:700;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Тема</div>'
        . '<div style="font-size:19px;font-weight:800;color:#15261d;line-height:1.35;">' . $title . '</div>'
        . '<div style="margin-top:14px;font-size:14px;color:' . CMK_MAIL_GREEN_2 . ';font-weight:600;">' . $date . ' &nbsp;·&nbsp; ' . $speaker . '</div>'
        . '</td></tr></table>';
    if ($link !== '') {
        $inner .= email_button($link, 'Принять участие');
    }
    $inner .= email_button($cabinet, 'Открыть личный кабинет', '#5d4037')
        . '<p style="margin:20px 0 0;font-size:13px;color:#5c6f63;line-height:1.6;">'
        . ($link !== '' ? 'Подробнее: <a href="' . h($link) . '" style="color:' . CMK_MAIL_GREEN . ';">' . h($link) . '</a><br>' : '')
        . 'Личный кабинет: <a href="' . h($cabinet) . '" style="color:' . CMK_MAIL_GREEN . ';">' . h($cabinet) . '</a>'
        . '</p>';

    return email_wrapper($inner);
}
