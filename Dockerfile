FROM php:8.5-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" zip gd mbstring \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite headers \
    && sed -ri -e 's!/var/www/html!/var/www/html/public!g' \
        /etc/apache2/sites-available/*.conf \
        /etc/apache2/apache2.conf \
        /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY public ./public
COPY lib ./lib
COPY tools ./tools
COPY data ./data

RUN chown -R www-data:www-data /var/www/html/data \
    && find /var/www/html/data -type d -exec chmod 0750 {} + \
    && find /var/www/html/data -type f -exec chmod 0640 {} +

EXPOSE 80
