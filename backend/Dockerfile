FROM php:8.5.12-fpm-alpine

# System dependencies
RUN apk add --no-cache \
    bash \
    curl \
    libpng-dev \
    libjpeg-turbo-dev \
    libwebp-dev \
    freetype-dev \
    libzip-dev \
    icu-dev \
    icu-libs \
    oniguruma-dev \
    mysql-client \
    nginx \
    supervisor

# PHP extensions
# bcmath is core in PHP 8.4+ — no separate install needed
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install gd
RUN docker-php-ext-install zip intl
# opcache is a built-in in PHP 8.5 — no install or enable step needed

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --ignore-platform-req=php*

# Copy application
COPY . .

# Remove any locally-generated bootstrap cache (built without dev packages, so
# stale service/package discovery files cause "class not found" on boot)
RUN rm -f bootstrap/cache/services.php bootstrap/cache/packages.php

# Remove any Windows-path symlink baked in by local dev, then set permissions
RUN rm -rf /var/www/html/public/storage \
 && chown -R www-data:www-data /var/www/html \
 && chmod -R 755 /var/www/html/storage \
 && chmod -R 755 /var/www/html/bootstrap/cache

# Copy configs
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/nginx.conf /etc/nginx/http.d/default.conf
COPY docker/php-security.ini /usr/local/etc/php/conf.d/99-security.ini
COPY docker/php-fpm-security.conf /usr/local/etc/php-fpm.d/zz-security.conf
COPY docker/start.sh /start.sh
RUN chmod +x /start.sh

# Expose HTTP port
EXPOSE 80

CMD ["/start.sh"]
