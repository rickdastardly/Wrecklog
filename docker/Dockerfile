# Wrecklog: PHP 8.3 + Apache, with bz2 for the history archives and GD for shrinking big icons.
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libbz2-dev bzip2 libpng-dev libwebp-dev \
 && docker-php-ext-configure gd --with-webp \
 && docker-php-ext-install bz2 pdo_mysql opcache gd \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers expires

# serve only public/, and let its .htaccess apply
ENV APACHE_DOCUMENT_ROOT=/var/www/wrecklog/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && printf '<Directory /var/www/wrecklog/public>\n  AllowOverride All\n  Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/wrecklog.conf \
 && a2enconf wrecklog \
 && printf 'memory_limit=512M\nmax_execution_time=60\nexpose_php=Off\ndisplay_errors=Off\ndisplay_startup_errors=Off\nlog_errors=On\nopcache.enable=1\nopcache.validate_timestamps=1\nopcache.revalidate_freq=2\n' > /usr/local/etc/php/conf.d/wrecklog.ini

COPY . /var/www/wrecklog
RUN rm -f /var/www/wrecklog/src/config.php && chmod +x /var/www/wrecklog/docker/*.sh

# settings come from the environment (.env), see src/config.docker.php
ENV WRECKLOG_CONFIG=/var/www/wrecklog/src/config.docker.php
# lets the admin page give Docker-specific update advice
ENV WRECKLOG_DOCKER=1
VOLUME /var/www/wrecklog/data
ENTRYPOINT ["/var/www/wrecklog/docker/entrypoint.sh"]
CMD ["web"]
