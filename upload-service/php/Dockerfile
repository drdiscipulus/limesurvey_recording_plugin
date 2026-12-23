FROM php:8.5-apache

WORKDIR /var/www/html

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

# ffmpeg/ffprobe check and remux every upload (MediaProcessor). Pinned to an
# exact Debian package: a security update in Debian makes this build fail
# until the pin is raised on purpose (see docs/admin/operations.md, Media Check).
ARG FFMPEG_DEBIAN_VERSION=7:7.1.5-0+deb13u1

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends "ffmpeg=${FFMPEG_DEBIAN_VERSION}"; \
    rm -rf /var/lib/apt/lists/*; \
    ffmpeg -hide_banner -version | head -n 1; \
    a2enmod rewrite; \
    sed -ri "s!/var/www/html!${APACHE_DOCUMENT_ROOT}!g" /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf; \
    sed -ri '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf; \
    mkdir -p /recordings /recording-state; \
    chown -R www-data:www-data /recordings /recording-state

COPY . /var/www/html/
COPY php.ini /usr/local/etc/php/conf.d/media-recording-upload.ini
COPY apache.conf /etc/apache2/conf-enabled/media-recording-upload.conf

RUN mkdir -p /var/www/html/var/recordings /var/www/html/var/state; \
    chown -R www-data:www-data /var/www/html/var

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD php -r '$headers = @get_headers("http://127.0.0.1/health"); exit(is_array($headers) && isset($headers[0]) && strpos($headers[0], " 200 ") !== false ? 0 : 1);'
