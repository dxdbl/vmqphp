FROM php:7.4-apache-bullseye

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public \
    APP_PORT=18080 \
    APACHE_BIND=127.0.0.1 \
    COMPOSER_ALLOW_SUPERUSER=1

RUN sed -i \
        -e 's|deb.debian.org/debian|archive.debian.org/debian|g' \
        -e 's|security.debian.org/debian-security|archive.debian.org/debian-security|g' \
        -e '/bullseye-updates/d' \
        -e '/bullseye-security/d' \
        /etc/apt/sources.list \
    && apt-get -o Acquire::Check-Valid-Until=false update \
    && apt-get install -y --no-install-recommends \
        curl \
        git \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath curl gd pdo_mysql \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --optimize-autoloader \
    --prefer-dist

COPY . .
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache-ports.conf /etc/apache2/ports.conf

RUN find application config route -type f -name '*.php' -print0 \
        | xargs -0 -n1 php -l \
    && mkdir -p runtime public/qr-code/image \
    && chown -R www-data:www-data runtime public/qr-code/image

EXPOSE ${APP_PORT}

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD curl --fail --silent --show-error "http://127.0.0.1:${APP_PORT}/think" > /dev/null || exit 1

CMD ["apache2-foreground"]
