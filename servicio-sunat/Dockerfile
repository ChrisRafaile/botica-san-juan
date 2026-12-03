# Imagen de produccion del microservicio SUNAT (OSE-Greenter) · Botica San Juan
# Misma base FrankenPHP + PHP 8.4 que el backend para evitar discrepancias de runtime.
FROM dunglas/frankenphp:1-php8.4-alpine

# Extensiones requeridas por Greenter 5.5 y CertificadoLoader (.p12 / SOAP / CDR ZIP)
RUN install-php-extensions \
        soap \
        openssl \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction

COPY . .

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# Render ejecuta contenedores sin privilegios y rechaza binarios con CAP_NET_BIND_SERVICE.
RUN setcap -r /usr/local/bin/frankenphp 2>/dev/null || true

ENV PORT=8081
EXPOSE 8081

CMD ["sh", "-c", "exec frankenphp php-server --root /app/public --listen 0.0.0.0:${PORT} --access-log"]
