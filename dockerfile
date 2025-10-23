FROM php:8.2-apache

# Gerekli paketler (sqlite dev + pkg-config) ve timezone
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libsqlite3-0 libsqlite3-dev pkg-config tzdata \
 && docker-php-ext-install pdo_sqlite \
 && rm -rf /var/lib/apt/lists/*


RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf

# PHP ayarları
COPY php.ini /usr/local/etc/php/conf.d/custom.ini

# Proje dosyaları
WORKDIR /var/www/html
COPY . .


RUN chown -R www-data:www-data public/sqlite

EXPOSE 80
CMD ["apache2-foreground"]

RUN mkdir -p /var/lib/appdata/sqlite \
 && chown -R www-data:www-data /var/lib/appdata