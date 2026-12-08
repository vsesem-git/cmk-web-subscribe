#!/usr/bin/env bash
# Установка ЦМК в Debian 12/13 или Ubuntu 22.04/24.04 (в т.ч. внутри LXC-контейнера).
# Alpine не поддерживается: этот скрипт использует apt и systemd.
#
#   /opt/cmk-web-subscribe/deploy/install.sh   (от root)
#
# Что делает (идемпотентно, повторный запуск безопасен):
#   1. ставит nginx, PHP-FPM и расширения (нужен PHP 8.1+);
#   2. настраивает nginx: веб-корень — public/ этого checkout;
#   3. создаёт каталог data/ (владелец — www-data);
#   4. создаёт пользователей admin и tester, если пользователей ещё нет;
#   5. прогоняет линтер и тесты и проверяет, что закрытые пути отдают 404.
#
# Переменные окружения:
#   CMK_SKIP_TESTER=1   не создавать тестового подписчика tester
set -euo pipefail

APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CREDS_FILE=/root/cmk-credentials.txt

say()  { printf '\n\033[1;32m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mВНИМАНИЕ:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31mОШИБКА:\033[0m %s\n' "$*" >&2; exit 1; }

if [[ $EUID -ne 0 ]]; then
    command -v sudo >/dev/null 2>&1 || die "Запустите от root (или установите sudo)."
    exec sudo -E bash "$0" "$@"
fi

# ---------- 0. Проверка ОС ----------
# shellcheck disable=SC1091
. /etc/os-release
case "${ID:-}" in
    debian|ubuntu) ;;
    *) die "ОС '${ID:-неизвестно}' не поддерживается. Нужны Debian 12/13 или Ubuntu 22.04/24.04 (Alpine — нет).";;
esac
command -v apt-get >/dev/null 2>&1 || die "Нет apt-get."

export DEBIAN_FRONTEND=noninteractive

# ---------- 1. Пакеты ----------
say "Установка пакетов (nginx, PHP-FPM)"
apt-get update -qq
apt-get install -y -qq nginx php-fpm php-cli php-mbstring php-curl ca-certificates curl >/dev/null

PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "Нужен PHP 8.1+, установлен $PHP_VER."
FPM_SOCK="/run/php/php${PHP_VER}-fpm.sock"
systemctl enable --now "php${PHP_VER}-fpm" >/dev/null
[[ -S "$FPM_SOCK" ]] || die "Нет сокета PHP-FPM: $FPM_SOCK"

# ---------- 2. Доступ www-data к коду ----------
# PHP-FPM работает под www-data. Если checkout лежит в домашнем каталоге (режим 750), код не будет виден.
if ! runuser -u www-data -- test -r "$APP_ROOT/public/index.php"; then
    die "www-data не может читать $APP_ROOT. Разверните проект в /opt (например, /opt/cmk-web-subscribe)."
fi

# ---------- 3. Данные ----------
say "Каталог данных: $APP_ROOT/data (владелец www-data)"
mkdir -p "$APP_ROOT/data/logs" "$APP_ROOT/data/cache"
chown -R www-data:www-data "$APP_ROOT/data"
chmod 750 "$APP_ROOT/data"

# ---------- 4. nginx ----------
say "Настройка nginx"
sed -e "s#__APP_ROOT__#${APP_ROOT}#g" -e "s#__FPM_SOCK__#${FPM_SOCK}#g" \
    "$APP_ROOT/deploy/nginx/cmk.conf.tpl" > /etc/nginx/sites-available/cmk.conf
ln -sf /etc/nginx/sites-available/cmk.conf /etc/nginx/sites-enabled/cmk.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t >/dev/null
systemctl enable --now nginx >/dev/null
systemctl reload nginx

# ---------- 5. Пользователи ----------
if [[ -s "$APP_ROOT/data/users.json" ]]; then
    say "Пользователи уже есть (data/users.json) — создание пропущено"
else
    say "Создание пользователей"
    ADMIN_PASS="$(runuser -u www-data -- php "$APP_ROOT/bin/make-user.php" --login=admin --role=admin | sed -n 's/^Пароль: //p')"
    {
        echo "Администратор: admin"
        echo "Пароль:        $ADMIN_PASS"
    } > "$CREDS_FILE"
    if [[ "${CMK_SKIP_TESTER:-0}" != "1" ]]; then
        TESTER_PASS="$(runuser -u www-data -- php "$APP_ROOT/bin/make-user.php" --login=tester --categories=all --expires=2030-12-31 --email=tester@example.com | sed -n 's/^Пароль: //p')"
        {
            echo "Подписчик:     tester (все направления, подписка до 2030-12-31)"
            echo "Пароль:        $TESTER_PASS"
        } >> "$CREDS_FILE"
    fi
    chmod 600 "$CREDS_FILE"
fi

# ---------- 6. Проверки ----------
say "Линтер и тесты"
(cd "$APP_ROOT" && php bin/lint.php . >/dev/null) || die "Линтер нашёл ошибки синтаксиса: php bin/lint.php ."
(cd "$APP_ROOT" && php tests/run.php) || die "Тесты не прошли: php tests/run.php"

say "Проверка HTTP (127.0.0.1)"
check() { # путь ожидаемый_код
    local code
    code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$1")" || code=000
    if [[ "$code" == "$2" ]]; then
        printf '  ok   %-28s %s\n' "$1" "$code"
    else
        die "$1: ожидался $2, получен $code"
    fi
}
check "/" 200
check "/api/index.php?action=me" 200
check "/assets/app.css" 200
check "/assets/nope.js" 404
check "/config.php" 404
check "/data/users.json" 404
check "/src/lib/users.php" 404
check "/.git/config" 404

IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
echo
echo "Готово. ЦМК работает."
echo
echo "  Внутри контейнера:   http://127.0.0.1/"
echo "  IP контейнера:       http://${IP:-<IP контейнера>}/"
echo "  С хоста (проброс):   http://localhost:8080/   (если создавали через create-container.sh)"
echo
echo "  Учётные записи (файл $CREDS_FILE, права 600):"
if [[ -r "$CREDS_FILE" ]]; then
    sed 's/^/    /' "$CREDS_FILE"
else
    echo "    (файл не создан — пользователи уже существовали)"
fi
echo
echo "  Журнал nginx:        /var/log/nginx/cmk-error.log"
echo "  Журнал PHP-FPM:      journalctl -u php${PHP_VER}-fpm"
echo "  Новый пароль:        runuser -u www-data -- php $APP_ROOT/bin/make-user.php --login=ИМЯ --reset-password"
