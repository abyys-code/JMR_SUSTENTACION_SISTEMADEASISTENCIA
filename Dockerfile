# syntax=docker/dockerfile:1
ARG NODE_IMAGE=node:24-bookworm-slim@sha256:dc26ae92c9fb15cf6b1d63e20f0944b2efe0f115b20e00be48fb23fceb061c54
ARG PHP_IMAGE=php:8.4-apache-bookworm@sha256:5d55c49594dd833e2e4ff677b65f7d8ff48817f443a60691d9b2b382413bba42

FROM ${NODE_IMAGE} AS frontend-development
WORKDIR /var/www/sigae/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/index.html frontend/vite.config.js ./
COPY frontend/src ./src
COPY frontend/public ./public
ARG VITE_API_URL=/api
ENV VITE_API_URL=${VITE_API_URL} VITE_API_PROXY_TARGET=http://app
EXPOSE 3000
CMD ["npm", "run", "dev", "--", "--host", "0.0.0.0", "--port", "3000", "--strictPort"]

FROM frontend-development AS frontend-build
RUN npm run build

FROM ${PHP_IMAGE} AS php-base
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev libzip-dev libxml2-dev \
    && docker-php-ext-install -j2 pdo_mysql mbstring zip opcache \
    && a2enmod rewrite headers ssl \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /var/www/sigae
COPY docker/php/sigae.ini /usr/local/etc/php/conf.d/zz-sigae.ini
COPY docker/apache/common.conf /etc/apache2/conf-enabled/sigae.conf
COPY docker/apache/routes.conf /etc/apache2/sigae-routes.conf
COPY docker/apache/http.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache/https.conf /etc/apache2/sites-available/sigae-https.conf
COPY docker/entrypoint.sh docker/prepare-env.php docker/check-env.php docker/healthcheck.php docker/watch-certificate.sh /opt/sigae/
COPY backend/app ./backend/app
COPY backend/config ./backend/config
COPY backend/routes ./backend/routes
COPY backend/public ./backend/public
COPY backend/bin ./backend/bin
COPY backend/scripts ./backend/scripts
COPY backend/bootstrap.php backend/composer.json ./backend/
RUN mkdir -p frontend/dist backend/storage/sessions /var/lib/sigae/tmp /var/lib/sigae/uploads /var/www/acme \
    && install -d -o root -g root -m 0700 /opt/sigae/private \
    && ln -s /run/sigae/backend-config .env \
    && chmod +x /opt/sigae/entrypoint.sh \
    && php -r 'foreach (["pdo_mysql","mbstring","zip","SimpleXML","zlib","iconv"] as $e) if (!extension_loaded($e)) {fwrite(STDERR,"Missing extension: $e\n");exit(1);}'
ENV TZ=America/Lima SIGAE_TLS=off
HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --retries=3 \
    CMD ["runuser", "-u", "www-data", "--", "php", "/opt/sigae/healthcheck.php"]
ENTRYPOINT ["/opt/sigae/entrypoint.sh"]
CMD ["apache2-foreground"]

FROM php-base AS development
COPY docker/dev-admin.php /opt/sigae/dev-admin.php
RUN printf 'opcache.validate_timestamps=1\nopcache.revalidate_freq=0\n' > /usr/local/etc/php/conf.d/zzz-development.ini

FROM php-base AS production
COPY --from=frontend-build /var/www/sigae/frontend/dist ./frontend/dist
EXPOSE 80 443
