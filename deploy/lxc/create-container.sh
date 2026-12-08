#!/usr/bin/env bash
# Запуск на ХОСТЕ (Linux с LXD). Создаёт Ubuntu-контейнер, клонирует проект из git
# и разворачивает ЦМК одной командой. Повторный запуск обновляет код и переустанавливает.
#
#   ./deploy/lxc/create-container.sh [имя] [ветка] [git-url]
#
# Пример (по умолчанию: контейнер cmk, ветка с текущей работой, GitHub):
#   ./deploy/lxc/create-container.sh
#   ./deploy/lxc/create-container.sh cmk main                       # после слияния в main
#
# Переменные окружения:
#   IMAGE=ubuntu:22.04   образ (по умолчанию ubuntu:24.04)
#   HOST_PORT=8080       порт на хосте (проброс на 80 в контейнере)
set -euo pipefail

NAME="${1:-cmk}"
BRANCH="${2:-arena/54fafb5c-cmk-web-subscribe}"
REPO="${3:-https://github.com/vsesem-git/cmk-web-subscribe.git}"
IMAGE="${IMAGE:-ubuntu:24.04}"
HOST_PORT="${HOST_PORT:-8080}"
APP_DIR=/opt/cmk-web-subscribe

say() { printf '\n\033[1;32m==>\033[0m %s\n' "$*"; }
die() { printf '\033[1;31mОШИБКА:\033[0m %s\n' "$*" >&2; exit 1; }

command -v lxc >/dev/null 2>&1 || die "Не найден LXD. Установите: sudo snap install lxd && sudo lxd init --auto"

say "Контейнер: $NAME ($IMAGE)"
if lxc info "$NAME" >/dev/null 2>&1; then
    echo "Контейнер уже есть — используем его."
    lxc start "$NAME" >/dev/null 2>&1 || true
else
    lxc launch "$IMAGE" "$NAME" -c limits.cpu=2 -c limits.memory=2GiB
fi

say "Ожидание сети и cloud-init"
for _ in $(seq 1 60); do
    if lxc exec "$NAME" -- getent hosts archive.ubuntu.com >/dev/null 2>&1; then
        break
    fi
    sleep 2
done
lxc exec "$NAME" -- cloud-init status --wait >/dev/null 2>&1 || true

say "Клонирование ветки $BRANCH в $APP_DIR"
lxc exec "$NAME" -- bash -c "
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git ca-certificates >/dev/null
if [ -d '$APP_DIR/.git' ]; then
    git -C '$APP_DIR' fetch -q origin
    git -C '$APP_DIR' checkout -q '$BRANCH'
    git -C '$APP_DIR' pull -q --ff-only origin '$BRANCH'
else
    git clone -q -b '$BRANCH' '$REPO' '$APP_DIR'
fi
"

say "Установка ЦМК внутри контейнера"
lxc exec "$NAME" -- bash "$APP_DIR/deploy/install-ubuntu.sh"

say "Проброс порта хост:$HOST_PORT -> контейнер:80"
if lxc config device show "$NAME" 2>/dev/null | grep -q '^http:'; then
    echo "Проброс уже настроен."
else
    lxc config device add "$NAME" http proxy listen="tcp:0.0.0.0:${HOST_PORT}" connect=tcp:127.0.0.1:80 >/dev/null
fi

IP="$(lxc list "$NAME" -c4 --format csv 2>/dev/null | cut -d' ' -f1)"
cat <<EOF

Откройте в браузере на этом компьютере:  http://localhost:${HOST_PORT}/
Или напрямую по IP контейнера:           http://${IP:-<IP>}/

Учётные данные: lxc exec $NAME -- cat /root/cmk-credentials.txt
Зайти в контейнер:  lxc exec $NAME -- bash
Обновить код:       lxc exec $NAME -- bash -c 'git -C /opt/cmk-web-subscribe pull && bash /opt/cmk-web-subscribe/deploy/install-ubuntu.sh'
Удалить всё:        lxc delete -f $NAME
EOF
