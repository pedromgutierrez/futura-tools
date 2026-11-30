FROM php:8.3-apache

# Extensões que Symfony/Doctrine precisam.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libicu-dev libzip-dev unzip git \
 && docker-php-ext-install pdo_mysql intl opcache zip \
 && a2enmod rewrite \
 && rm -rf /var/lib/apt/lists/*

# Composer (binário oficial).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Document root → public/ (front controller do Symfony).
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

WORKDIR /var/www/html

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh
ENTRYPOINT ["docker-entrypoint.sh"]
