# Конфиг nginx для ЦМК. Файл создаётся из шаблона deploy/install-ubuntu.sh.
# Веб-корень — public/ этого checkout. Всё, что вне public/ (data/, src/, config.php, tests/), недоступно по HTTP.
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;

    root __APP_ROOT__/public;
    index index.php;

    access_log /var/log/nginx/cmk-access.log;
    error_log  /var/log/nginx/cmk-error.log;

    # JSON-тело API ограничено приложением 5 МБ; запас на заголовки
    client_max_body_size 6m;
    charset utf-8;

    # Скрытые файлы (.git, .env, .htaccess) не отдаём
    location ~ /\. {
        deny all;
    }

    # Статика: только существующие файлы; несуществующие имена в /assets/ — 404
    location /assets/ {
        try_files $uri =404;
        expires 1d;
        add_header Cache-Control "public";
        add_header X-Content-Type-Options "nosniff" always;
    }

    # Всё остальное — через роутер приложения (страница, /api, 404)
    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:__FPM_SOCK__;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_read_timeout 60;
    }
}
