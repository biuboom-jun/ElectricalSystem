FROM php:8.3-fpm-alpine AS app

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .

# Login increments the counter in data.js, so the PHP worker needs write access.
RUN chmod 664 data.js

FROM nginx:1.27-alpine

COPY nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html /var/www/html
RUN chown -R nginx:nginx /var/www/html && chmod 664 /var/www/html/data.js
