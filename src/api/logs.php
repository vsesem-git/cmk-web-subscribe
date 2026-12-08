<?php
/**
 * Журналы для администратора: входы, просмотры, письма. Экспорт в CSV. Проверка SMTP.
 */

declare(strict_types=1);

/** Отдать CSV-файл. Все ячейки проходят через csv_safe (защита от формул). */
function csv_download(string $filename, array $header, callable $eachRow): void
{
    if (!defined('CMK_TEST_MODE')) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
    }
    echo "\xEF\xBB\xBF"; // BOM для корректной кириллицы в Excel
    $out = fopen('php://output', 'w');
    fputcsv($out, array_map('csv_safe', $header), ';');
    $eachRow(function (array $cells) use ($out): void {
        fputcsv($out, array_map('csv_safe', $cells), ';');
    });
    fclose($out);
}

/** Ключ журнала → файл. */
function log_file_for(string $type): ?string
{
    return ['login' => CMK_LOG_LOGIN, 'views' => CMK_LOG_VIEWS, 'mail' => CMK_LOG_MAIL][$type] ?? null;
}

function api_logs(string $action, string $method, array $query, array $body): bool
{
    switch ($action) {
        case 'logs_summary':
            api_require_method($method, 'GET');
            require_admin();
            json_response([
                'ok' => true,
                'counts' => [
                    'logins' => log_count(CMK_LOG_LOGIN, fn() => true),
                    'logins_ok' => log_count(CMK_LOG_LOGIN, fn($x) => !empty($x['ok'])),
                    'views' => log_count(CMK_LOG_VIEWS, fn() => true),
                    'mails' => log_count(CMK_LOG_MAIL, fn() => true),
                    'mails_ok' => log_count(CMK_LOG_MAIL, fn($x) => !empty($x['ok'])),
                ],
            ]);
            return true;

        case 'logs_list':
            api_require_method($method, 'GET');
            require_admin();
            $type = (string) ($query['type'] ?? 'views');
            $file = log_file_for($type) ?? CMK_LOG_VIEWS;
            $rows = array_reverse(log_tail($file, 500));   // новые сверху, не больше 500 строк
            json_response(['ok' => true, 'type' => $type, 'rows' => $rows]);
            return true;

        case 'logs_export':
            api_require_method($method, 'GET');
            require_admin();
            $type = (string) ($query['type'] ?? 'views');
            if ($type === 'login') {
                csv_download('login_log.csv', ['Дата', 'Логин', 'Результат', 'Причина', 'IP'], function (callable $emit): void {
                    log_each(CMK_LOG_LOGIN, fn($r) => $emit([$r['ts'] ?? '', $r['login'] ?? '', ($r['ok'] ?? false) ? 'успех' : 'ошибка', $r['reason'] ?? '', $r['ip'] ?? '']));
                });
            } elseif ($type === 'mail') {
                csv_download('mail_log.csv', ['Дата', 'Отправитель', 'Получатель', 'Тип', 'Тема', 'Результат', 'Ошибка'], function (callable $emit): void {
                    log_each(CMK_LOG_MAIL, fn($r) => $emit([$r['ts'] ?? '', $r['by'] ?? '', $r['to'] ?? '', $r['mail_type'] ?? '', $r['subject'] ?? '', ($r['ok'] ?? false) ? 'отправлено' : 'ошибка', $r['error'] ?? '']));
                });
            } else {
                csv_download('views_log.csv', ['Дата', 'Логин', 'ID вебинара', 'Тема', 'IP'], function (callable $emit): void {
                    log_each(CMK_LOG_VIEWS, fn($r) => $emit([$r['ts'] ?? '', $r['login'] ?? '', $r['webinar_id'] ?? '', $r['title'] ?? '', $r['ip'] ?? '']));
                });
            }
            if (defined('CMK_TEST_MODE')) {
                return true;
            }
            exit;

        case 'user_views':
            api_require_method($method, 'GET');
            require_admin();
            $login = clean_str($query['login'] ?? '', 40);
            json_response(['ok' => true, 'login' => $login, 'views' => user_view_summary($login)]);
            return true;

        case 'smtp_test':
            api_require_method($method, 'POST');
            $admin = require_admin();
            $key = (string) $admin['login'];
            if (rl_blocked('smtp-test', $key, LIMIT_SMTP_TEST, LIMIT_SMTP_TEST_WINDOW)) {
                json_response(['ok' => false, 'error' => 'Слишком часто. Повторите через несколько минут.'], 429);
            }
            rl_hit('smtp-test', $key, LIMIT_SMTP_TEST_WINDOW);
            $to = clean_str($body['email'] ?? '', 254);
            if (!is_email($to)) {
                json_response(['ok' => false, 'error' => 'Укажите корректный email для теста.'], 422);
            }
            $html = '<div style="font-family:Arial,sans-serif;padding:20px">'
                . '<h2 style="color:#20543f">Проверка SMTP — ' . h(BRAND_SHORT) . '</h2>'
                . '<p>Это тестовое письмо. Если вы его получили — почта настроена корректно.</p>'
                . '<p style="color:#5c6f63;font-size:13px">Отправлено: ' . h(date('d.m.Y H:i')) . '</p></div>';
            $res = send_mail($to, 'Проверка SMTP — ' . BRAND_SHORT, $html);
            log_mail((string) $admin['login'], $to, 'test', 'Проверка SMTP', $res['ok'], $res['detail']);
            if (!$res['ok']) {
                // техническая причина — в журнале писем; здесь только общий текст
                json_response(['ok' => false, 'error' => $res['error'] . ' Подробности — в журнале писем.'], 502);
            }
            json_response(['ok' => true]);
            return true;
    }
    return false;
}
