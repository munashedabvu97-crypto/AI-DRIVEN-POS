FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev libonig-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo pdo_mysql pdo_pgsql pgsql mysqli gd zip \
    && a2enmod rewrite headers expires \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R u+rwX,go+rX /var/www/html \
    && printf 'upload_max_filesize=20M\npost_max_size=24M\nmemory_limit=256M\nmax_execution_time=300\ndisplay_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/pos.ini \
    && printf '<Directory /var/www/html>\nAllowOverride All\nRequire all granted\n</Directory>\n' > /etc/apache2/conf-available/pos.conf \
    && a2enconf pos

ENV APACHE_DOCUMENT_ROOT=/var/www/html
EXPOSE 80
