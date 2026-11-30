# aws-bedrock v2 (PHP)
# Build context: proje kökü (arayüz dosyaları aws-bedrock-backend/static'ten ortak kullanılır)

# ---- bağımlılıklar
FROM composer:2 AS vendor
WORKDIR /app
COPY aws-bedrock-backend-php/composer.json ./
COPY aws-bedrock-backend-php/src ./src
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader

# ---- çalışma imajı
FROM php:8.4-apache

RUN docker-php-ext-install opcache \
 && a2enmod headers ssl \
 # Yalnızca HTTPS: düz HTTP (80) dinlenmez
 && echo "Listen 443" > /etc/apache2/ports.conf \
 # www-data'yı uid/gid 1000 yap: Python sürümüyle aynı veri volume'ünü yazabilsin
 && groupmod -g 1000 www-data && usermod -u 1000 -g 1000 www-data \
 && mkdir -p /data && chown www-data:www-data /data

COPY aws-bedrock-backend-php/docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY aws-bedrock-backend-php/docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY aws-bedrock-backend-php/src ./src
COPY aws-bedrock-backend-php/bin ./bin
COPY aws-bedrock-backend-php/resources ./resources
COPY aws-bedrock-backend-php/public ./public
COPY aws-bedrock-backend/static ./public/static

ENV DB_PATH=/data/bedrock.db

EXPOSE 443
# Sertifika CA'ya karşı doğrulanarak HTTPS ile kontrol edilir
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s \
  CMD php -r "\$c = stream_context_create(['ssl' => ['cafile' => '/certs/ca.crt', 'verify_peer' => true]]); exit(@file_get_contents('https://localhost/api/health', false, \$c) === false ? 1 : 0);"
