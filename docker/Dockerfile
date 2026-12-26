FROM php:8.6-cli-alpine@sha256:f8de47c5fe9444c5f58d92e16955465c31a6fe7667e0324eaf6d72ac8e54905a

# Install system dependencies
RUN apk add --no-cache \
    git \
    unzip \
    curl \
    libzip-dev \
    icu-dev \
    && docker-php-ext-install \
    zip \
    intl \
    pcntl

# Install Composer
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e \
    /usr/bin/composer /usr/bin/composer

# Install PCOV for code coverage
RUN apk add --no-cache $PHPIZE_DEPS \
    && pecl install pcov-1.0.12 \
    && docker-php-ext-enable pcov

# Set working directory
WORKDIR /app

# Set recommended PHP settings for development and create a non-root user. The Composer cache
# must exist and belong to that user, because a new volume takes over the owner of the directory.
RUN echo "memory_limit=512M" >> /usr/local/etc/php/conf.d/docker-php-memory.ini \
    && echo "error_reporting=E_ALL" >> /usr/local/etc/php/conf.d/docker-php-errors.ini \
    && echo "display_errors=On" >> /usr/local/etc/php/conf.d/docker-php-errors.ini \
    && addgroup -g 1000 developer \
    && adduser -D -u 1000 -G developer developer \
    && install -d -o developer -g developer \
        /home/developer/.composer /home/developer/.composer/cache

USER developer

# A shell for development commands. There is no service whose health could be checked.
HEALTHCHECK NONE

CMD ["php", "-v"]
