# Dockerfile
FROM php:8.4-fpm-alpine AS php-base

# Install runtime dependencies and compile PHP extensions without retaining build headers
RUN apk add --no-cache \
    nginx \
    curl \
    supervisor \
    libpng \
    libwebp \
    libjpeg-turbo \
    freetype \
    libzip \
    oniguruma \
    libxml2 \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        linux-headers \
        libpng-dev \
        libwebp-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        libzip-dev \
        oniguruma-dev \
        libxml2-dev \
    && docker-php-ext-configure gd --with-webp --with-jpeg --with-freetype \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd opcache zip \
    && pecl install -o -f redis < /dev/null \
    && rm -rf /tmp/pear \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && php -m | grep -qi '^redis$'

FROM php-base AS composer-builder

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apk add --no-cache git unzip

WORKDIR /var/www/html
COPY . .
RUN composer install --optimize-autoloader --no-dev --no-interaction --no-progress

FROM node:22-alpine AS frontend-builder

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=composer-builder /var/www/html/vendor ./vendor
RUN npm run build

FROM php-base AS runtime

WORKDIR /var/www/html

COPY --from=composer-builder /var/www/html /var/www/html
COPY --from=frontend-builder /app/public/build /var/www/html/public/build
RUN rm -f /var/www/html/public/hot

# Copy konfigurasi Nginx, Supervisor, dan PHP
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini
COPY docker/php/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-polylife.conf

# Set permissions for non-root www-data runtime (including public/ for storage:link)
RUN mkdir -p /var/lib/nginx/tmp /var/log/nginx /run/nginx /var/www/html/storage /var/www/html/bootstrap/cache \
    && chown -R www-data:www-data \
        /var/www/html/storage \
        /var/www/html/bootstrap/cache \
        /var/www/html/public \
        /var/lib/nginx \
        /var/log/nginx \
        /run/nginx

USER www-data

EXPOSE 80

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
