# ЦМК — Вебинары для подписчиков (PHP)

Веб-приложение: список вебинаров с фильтрами по направлениям, вкладками периодов и
карточками/таблицей; роли «администратор» и «подписчик»; управление пользователями
(в том числе массовое создание по списку); отправка писем «доступ» и «приглашение»
через SMTP; журналы входов, просмотров и писем.

## Структура

```
public/                  — ВЕБ-КОРЕНЬ. Только то, что должно быть доступно из браузера
  index.php              — роутер: страница приложения, /api, /assets/<белый список>; остальное — 404
  api/index.php          — точка входа API (?action=...)
  assets/                — app.css, app.js, шрифт Golos (woff2), logo.svg, hero.svg
config.php               — конфигурация по умолчанию (вне веб-корня)
config.local.example.php — пример локальных переопределений (config.local.php не хранится в git)
src/
  bootstrap.php          — подключение библиотек в нужном порядке
  lib/                   — http, validate, storage (JSON + flock), ratelimit, security (сессии, CSRF, роли),
                           categories (справочник направлений), users, access (правила доступа к вебинарам),
                           logs (JSON Lines, CSV без формул), webinars (источник с защитой от SSRF),
                           email_templates, mailer (PHPMailer)
  api/                   — router (диспетчер), core, users, settings, mail, logs
  templates/             — page.php (страница), modals.php (модальные окна)
vendor/PHPMailer/        — PHPMailer 7.5.0 (без Composer)
data/                    — данные во время работы (в git не попадают, кроме webinars.json)
tests/run.php            — тесты без зависимостей
bin/lint.php             — проверка синтаксиса всех PHP-файлов
ANALYSIS.md              — аналитический отчёт и план работ
```

## Быстрый запуск в LXC-контейнере (Ubuntu)

Нужен Linux-компьютер с LXD (`sudo snap install lxd && sudo lxd init --auto`).
Один запуск на хосте создаёт контейнер Ubuntu 24.04, клонирует проект из git и поднимает всё:

```sh
git clone -b arena/54fafb5c-cmk-web-subscribe https://github.com/vsesem-git/cmk-web-subscribe.git
cd cmk-web-subscribe
./deploy/lxc/create-container.sh
```

Потом откройте **http://localhost:8080/** на хосте. Логины и пароли лежат в контейнере:
`lxc exec cmk -- cat /root/cmk-credentials.txt` (администратор `admin` и подписчик `tester`).

Что делает скрипт: `lxc launch` → установка git → `git clone` в `/opt/cmk-web-subscribe` →
`deploy/install-ubuntu.sh` (nginx, PHP-FPM, веб-корень `public/`, создание пользователей,
линтер, тесты, проверка 404 на закрытые пути) → проброс порта 8080.

Повторный запуск с теми же аргументами обновляет код из git и переустанавливает конфиг.
Параметры: `./deploy/lxc/create-container.sh [имя] [ветка] [git-url]`, переменные `IMAGE`, `HOST_PORT`.

Если репозиторий приватный, в контейнере нужна авторизация git (`lxc exec cmk -- gh auth login`
или SSH-ключ) — иначе клонирование не пройдёт.

Внутри контейнера без хост-скрипта (например, на своей Ubuntu-VM):

```sh
sudo git clone -b arena/54fafb5c-cmk-web-subscribe https://github.com/vsesem-git/cmk-web-subscribe.git /opt/cmk-web-subscribe
sudo /opt/cmk-web-subscribe/deploy/install-ubuntu.sh
```

Создать пользователя или сбросить пароль вручную:

```sh
sudo -u www-data php bin/make-user.php --login=ivan --categories=all --expires=2030-12-31
sudo -u www-data php bin/make-user.php --login=admin --reset-password
```

## Требования

- PHP **8.1+** (используются `never`, `readonly`, `str_starts_with`). Расширения: `json`, `mbstring`,
  `curl` (для источника вебинаров), `openssl` (SMTP/TLS).
- Веб-сервер, который направляет все запросы в `public/index.php` и не отдаёт каталоги вне `public/`.
- Каталог `data/` (или `CMK_DATA_DIR`) доступен PHP на запись и **не** находится внутри веб-корня.

## Установка

1. Разверните проект так, чтобы веб-корнем был каталог `public/` (для Ubuntu — `deploy/install-ubuntu.sh`).
2. Скопируйте `config.local.example.php` в `config.local.php` и задайте свои значения.
3. Создайте администратора: `php bin/make-user.php --login=admin --role=admin` (пароль выводится один раз).
   Демо-доступов в репозитории нет.
4. Включите HTTPS. В настройках администратора задайте SMTP и, при необходимости, адрес источника вебинаров.

### Nginx

```nginx
root /var/www/cmk/public;
location / { try_files $uri /index.php?$query_string; }
location ~ \.php$ { include fastcgi_params; fastcgi_pass unix:/run/php/php-fpm.sock;
                    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; }
```

### Apache

Веб-корень — `public/`. Если Apache смотрит в корень проекта, создайте в нём `.htaccess`
с перенаправлением на `public/` и запретом доступа к `data/`, `src/`, `vendor/`, `tests/`,
`bin/`, `config*.php`. В репозитории `.htaccess` не хранится: защита обеспечивается
структурой каталогов и роутером.

## Безопасность (что реализовано)

- **Права на сервере.** Список вебинаров, ссылки на участие и запись, просмотр, письма — проверяются
  на сервере (`src/lib/access.php`). Истёкшая подписка и отключённый пользователь не получают ничего.
  Сессия перечитывает пользователя при каждом запросе.
- **Письма.** Администратор отправляет «доступ» и «приглашение» на любой адрес. Подписчик — только
  «доступ», только на email из своего профиля и только по доступным ему вебинарам.
- **Лимиты.** Вход: по логину и по IP (`LIMIT_LOGIN_*`). Письма: на пользователя и на IP
  (`LIMIT_MAIL_*`). Тест SMTP (`LIMIT_SMTP_TEST`). Счётчики хранятся в `data/ratelimit.json`,
  не в сессии, поэтому новая cookie их не обнуляет.
- **CSRF.** Все изменяющие запросы, включая вход, требуют токен.
- **Сессии.** Cookie `cmk_sid`: HttpOnly, SameSite=Strict, Secure по HTTPS; привязка к User-Agent;
  смена пароля и выход завершают сессии (`session_epoch`).
- **Данные.** Запись JSON — под блокировкой (`flock`), атомарно (tmp + rename). Журналы — JSON Lines,
  очистка не теряет параллельно добавленные строки.
- **CSV.** Ячейки, начинающиеся с `= + - @`, экранируются апострофом.
- **Ссылки.** В `href` попадают только `http(s)`. Превью письма — в `iframe` с `sandbox=""`.
- **Источник вебинаров.** Только `https`, без учётных данных в адресе, без редиректов, адрес
  проверяется на внутренние диапазоны, соединение закреплено за проверенным IP, ограничен размер.
- **Пароли.** Хранятся только как bcrypt-хеши. Генерируемые пароли — 8 символов, с цифрой,
  заглавной, строчной и спецсимволом. Пароль SMTP не отдаётся в браузер и не выгружается в экспорт.
- **Администрирование.** Нельзя отключить или понизить себя и последнего активного администратора.
  Импорт конфигурации проверяет каждого пользователя и требует хотя бы одного активного администратора.
- **Заголовки.** CSP (`default-src 'self'`, без внешних ресурсов), `X-Frame-Options: DENY`,
  `nosniff`, `Referrer-Policy`, HSTS по HTTPS.

## Направления

Справочник — `src/lib/categories.php`. Ключи: `zhkh`, `zdrav`, `electro`, `eco`, `build`,
`land`, `goz`, `gas`, а также `other` (ПРОЧЕЕ — только для вебинаров без известного направления;
назначить подписчику его нельзя). Значение поля `direction` в данных может быть ключом,
подписью или синонимом (например, «ЖКХ», «Газоснабжение»). Подписи и цвета можно переопределить
в настройках администратора.

## Журналы и очистка

- Журналы: `data/logs/login.jsonl`, `views.jsonl`, `mail.jsonl`. Экспорт в CSV — в настройках.
- Авто-очистка по правилам (дни и максимум строк) выполняется при обращении к API, но не чаще раза
  в сутки — cron не нужен.

## Тесты и проверки

```sh
php bin/lint.php .     # синтаксис всех PHP-файлов
php tests/run.php      # тесты (данные — во временном каталоге)
```

Оба запуска описаны в CI-конфиге `ci/github-actions-ci.yml` (PHP 8.1–8.4). Перенесите его в `.github/workflows/ci.yml`, когда будет право `workflows`.

## Ассеты

- `app.css` и `app.js` подключаются с версией по mtime (`asset()`), поэтому после обновления
  браузер получает новый файл, а неизменившиеся берутся из кэша.
- Шрифт Golos и логотипы — локальные файлы `public/assets/`. Внешних CDN, шрифтов и скриптов нет.
