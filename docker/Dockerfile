# syntax=docker/dockerfile:1
#
# Drupal application image (PHP 8.3 + Apache), used by BOTH Drupal containers.
# LOCAL DEVELOPMENT / DEMONSTRATION ONLY.
#
# Paths intentionally match the Ansible project:
#   Composer project : /var/www/drupal          (ansible: drupal_root)
#   Apache docroot   : /var/www/drupal/web      (ansible: drupal_docroot)
#   Health check     : /var/www/health/healthz.php, served at /healthz

FROM php:8.3-apache

ARG DRUPAL_VERSION=11.4.14
ARG DRUSH_VERSION=^13

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_HOME=/tmp/composer

# System libraries + the PHP extensions Drupal needs.
#   gd, pdo_mysql, opcache, zip, intl : installed here
#   mbstring, dom, xml, curl, fileinfo, ctype, tokenizer... : already built into the official image
#   redis (phpredis)                  : used by the Drupal Redis module
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd pdo_mysql opcache zip intl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Drupal "recommended-project" structure, pinned to an exact core release.
# Drush is required by the init script; drupal/redis provides the Redis cache backend.
WORKDIR /var/www/drupal
RUN composer create-project "drupal/recommended-project:${DRUPAL_VERSION}" . \
        --no-interaction --no-dev \
    && composer require "drush/drush:${DRUSH_VERSION}" drupal/redis \
        --no-interaction --update-no-dev --optimize-autoloader \
    && composer clear-cache

# PHP and Apache configuration
COPY php/90-drupal.ini /usr/local/etc/php/conf.d/90-drupal.ini
COPY apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY apache/drupal-local.conf /etc/apache2/conf-available/drupal-local.conf
RUN a2enconf drupal-local

# Health check endpoint (outside the Drupal docroot, like the Ansible setup)
COPY drupal/healthz.php /var/www/health/healthz.php

# Drupal settings: contains no secrets, reads everything from environment variables.
COPY drupal/settings.php /var/www/drupal/web/sites/default/settings.php

# One-shot installer helper (run by the drupal-init service, never by the web containers)
COPY scripts/drupal-init.sh /usr/local/bin/drupal-init
COPY scripts/db-has-drupal.php /usr/local/bin/db-has-drupal.php

# Writable locations. The compose file mounts shared volumes over files/ and /var/www/private;
# a new empty volume inherits this ownership.
RUN chmod 0755 /usr/local/bin/drupal-init \
    && mkdir -p /var/www/drupal/web/sites/default/files \
                /var/www/private/files \
                /var/www/private/config/sync \
    && chown -R www-data:www-data /var/www/drupal/web/sites/default/files /var/www/private \
    && chown www-data:www-data /var/www/drupal/web/sites/default/settings.php \
    && chmod 0444 /var/www/drupal/web/sites/default/settings.php

EXPOSE 80
CMD ["apache2-foreground"]
