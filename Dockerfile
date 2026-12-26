# TripNest website: Apache with PHP 8.2
FROM php:8.2-apache

# pdo_mysql talks to the database, opcache makes PHP faster.
# .htaccess needs the four Apache modules.
RUN docker-php-ext-install pdo_mysql opcache \
    && a2enmod rewrite headers expires deflate \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Sign-in sessions get their own folder, so it can be kept on a volume
RUN mkdir -p /var/lib/php/sessions \
    && chown www-data:www-data /var/lib/php/sessions \
    && chmod 700 /var/lib/php/sessions \
    && printf '%s\n' \
        'session.save_path = /var/lib/php/sessions' \
        'session.gc_probability = 1' \
        'expose_php = Off' \
        > "$PHP_INI_DIR/conf.d/tripnest.ini"

# Let .htaccess work, and do not tell visitors the Apache version
RUN printf '%s\n' \
        'ServerName localhost' \
        'ServerTokens Prod' \
        'ServerSignature Off' \
        '<Directory /var/www/html>' \
        '    AllowOverride All' \
        '    Require all granted' \
        '</Directory>' \
        > /etc/apache2/conf-available/tripnest.conf \
    && a2enconf tripnest

COPY . /var/www/html/

# The example file reads the TRIPNEST_DB_* settings of the container.
# Everyone may read the files; only root may change them.
RUN cp /var/www/html/config/config.example.php /var/www/html/config/config.php \
    && chmod -R a+rX,go-w /var/www/html

EXPOSE 80

# Healthy means: Apache, PHP and the database all answer
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/api/lookups.php") === false ? 1 : 0);'
