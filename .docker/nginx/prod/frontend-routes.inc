# Next.js catch-all. Included by the public server blocks only.
location / {
    proxy_pass http://frontend:3000;
    proxy_http_version 1.1;
    # $http_host keeps :8088 in IP mode; identical to $host on 80/443.
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $origin_scheme;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $connection_upgrade;
    proxy_read_timeout 60s;
}

# Dotfiles are never served by Laravel or Next through this server.
location ~ /\.(?!well-known) {
    deny all;
}
