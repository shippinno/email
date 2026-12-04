# syntax=docker/dockerfile:1
FROM composer:2 AS composer
FROM ubuntu:24.04

ENV TZ=Asia/Tokyo
ARG DEBIAN_FRONTEND=noninteractive
ARG INSTALL_XDEBUG=true

# PHP and extensions receive Ubuntu's packaged security updates on rebuild.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates curl tzdata zip unzip git supervisor openssh-client \
        php8.3-cli php8.3-fpm php8.3-bcmath php8.3-curl php8.3-gd \
        php8.3-intl php8.3-mbstring php8.3-mysql php8.3-opcache \
        php8.3-readline php8.3-soap php8.3-sqlite3 php8.3-xml php8.3-zip; \
    if [ "$INSTALL_XDEBUG" = true ]; then \
        apt-get install -y --no-install-recommends php-xdebug; \
    fi; \
    ln -snf /usr/share/zoneinfo/$TZ /etc/localtime; \
    echo "$TZ" > /etc/timezone; \
    mkdir -p /run/php; \
    ln -s /usr/sbin/php-fpm8.3 /usr/local/bin/php-fpm; \
    rm -rf /var/lib/apt/lists/*; \
    php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 ? 0 : 1);'

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY php.ini /etc/php/8.3/mods-available/app.ini
COPY php-fpm.conf /etc/php/8.3/fpm/pool.d/zz-docker.conf
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint-app.sh
RUN set -eux; \
    ln -s /etc/php/8.3/mods-available/app.ini /etc/php/8.3/cli/conf.d/99-app.ini; \
    ln -s /etc/php/8.3/mods-available/app.ini /etc/php/8.3/fpm/conf.d/99-app.ini; \
    chmod +x /usr/local/bin/docker-entrypoint-app.sh; \
    php-fpm -t

WORKDIR /var/www/html
EXPOSE 9000
STOPSIGNAL SIGQUIT
ENTRYPOINT ["/usr/local/bin/docker-entrypoint-app.sh"]
CMD ["php-fpm", "-F"]
