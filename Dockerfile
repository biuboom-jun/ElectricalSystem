FROM php:8.3-fpm-alpine AS app

WORKDIR /var/www/html
RUN apk add --no-cache sqlite-dev oniguruma-dev && docker-php-ext-install pdo_sqlite mbstring
COPY --chown=www-data:www-data . .
RUN mkdir -p storage && chown -R www-data:www-data storage && chmod 770 storage

FROM nginx:1.27-alpine

COPY nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html /var/www/html
RUN chown -R nginx:nginx /var/www/html
