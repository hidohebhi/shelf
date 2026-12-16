FROM php:8.3-apache

RUN docker-php-ext-install pdo_sqlite \
    && a2enmod rewrite \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf \
    && mkdir -p /data \
    && chown -R www-data:www-data /data

ENV DATA_DIR=/data
WORKDIR /var/www/html
COPY app /var/www/html/app
COPY public /var/www/html/public

EXPOSE 80
