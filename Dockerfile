FROM php:8.2-apache

# Install system dependencies and compile required PHP extensions (MySQL, SQLite, GD, cURL)
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpng-dev \
        libjpeg-dev \
        libwebp-dev \
        libfreetype6-dev \
        libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo pdo_mysql mysqli pdo_sqlite gd \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Raise upload limits cleanly for College IDs, club banners, and event posters
RUN printf "upload_max_filesize=8M\npost_max_size=12M\n" > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/www/html/uploads \
    && chown -R www-data:www-data /var/www/html/uploads \
    && chmod 755 /var/www/html/uploads

EXPOSE 80

# Support dynamic $PORT injected by Railway / Render / Cloud Run while keeping localhost port 80 default
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -i \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf && sed -i \"s/:80/:${PORT}/g\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
