# Dockerfile
FROM php:8.4-fpm-alpine

# Install dependencies sistem
RUN apk add --no-cache \
    nginx \
    nodejs \
    npm \
    curl \
    zip \
    unzip \
    git \
    supervisor \
    libpng-dev \
    libwebp-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libzip-dev \
    oniguruma-dev \
    libxml2-dev

# Install ekstensi PHP
RUN docker-php-ext-configure gd --with-webp --with-jpeg --with-freetype \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd opcache zip \
    && apk add --no-cache --virtual .phpize-deps $PHPIZE_DEPS linux-headers \
    && pecl install -o -f redis < /dev/null \
    && rm -rf /tmp/pear \
    && docker-php-ext-enable redis \
    && apk del .phpize-deps \
    && php -m | grep -qi '^redis$'

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy file project
COPY . .

# Install dependencies Laravel
RUN composer install --optimize-autoloader --no-dev

# ─── TAMBAHKAN DUA BARIS INI ───
# Install module frontend dan compile assets menggunakan Vite
RUN npm ci
RUN npm run build
RUN rm -rf node_modules
# ───────────────────────────────

# Set permission
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Copy konfigurasi Nginx dan Supervisor
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini
COPY docker/php/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-polylife.conf

EXPOSE 80

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
