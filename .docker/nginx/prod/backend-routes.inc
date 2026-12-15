# Laravel routes. Included by every server block (public and internal).
# Upstream names (app, frontend) are resolved when nginx starts. After recreating
# app or frontend, restart web too (the deploy script does this).

# Next.js owns this one route under /api (frontend/app/api/admin-file).
location ^~ /api/admin-file {
    proxy_pass http://frontend:3000;
    proxy_http_version 1.1;
    # $http_host keeps :8088 in IP mode; identical to $host on 80/443.
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $origin_scheme;
}

# Prometheus metrics are not exposed publicly.
location = /prometheus {
    return 404;
}

location ~ ^/(api|sanctum|up|horizon)(/|$) {
    include fastcgi_params;
    fastcgi_pass app:9000;
    fastcgi_param SCRIPT_FILENAME /app/public/index.php;
    fastcgi_param DOCUMENT_ROOT /app/public;
    fastcgi_param HTTPS $fcgi_https;
    fastcgi_hide_header X-Powered-By;
    fastcgi_read_timeout 60s;
    fastcgi_buffer_size 32k;
    fastcgi_buffers 16 16k;
}

# Uploaded files (named volume app_storage, mounted read-only).
location ^~ /storage/ {
    alias /app/storage/app/public/;
    expires 7d;
    access_log off;
}
