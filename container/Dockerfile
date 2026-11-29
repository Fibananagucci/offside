FROM python:3.14.10-slim-bookworm@sha256:e60ad028afdcdd14772a3d46decf0eaf616720f9102aeb4397a2045ff6718c3d AS python
FROM php:8.4.28-cli-bookworm@sha256:93a0fed307238c5645ccff9d4b87625bd5b96fdfa987e243dab531fd6140bac8

# Both official images use Debian bookworm; do not copy Windows runtimes or wheels.
COPY --from=python /usr/local/ /usr/local/
RUN apt-get update && apt-get install -y --no-install-recommends \
      ca-certificates libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev \
      libicu-dev libonig-dev libzip-dev libexpat1 libffi8 libsqlite3-0 libgomp1 \
      libbz2-1.0 liblzma5 libreadline8 libncursesw6 libuuid1 libzstd1 libssl3 \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j2 gd intl mbstring mysqli pdo_mysql zip exif \
    && ldconfig && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/offside
COPY scripts/media-requirements.txt /opt/offside/scripts/media-requirements.txt
RUN python3 -m pip install --no-cache-dir --only-binary=:all: -r scripts/media-requirements.txt \
    && python3 -m pip check
COPY container/ /opt/offside/container/
COPY config/polylang-package.json /opt/offside/config/polylang-package.json
RUN python3 container/fetch-packages.py
COPY scripts/*.php /opt/offside/scripts/
COPY wp-content/plugins/offside-core/ /opt/offside/wp-content/plugins/offside-core/
COPY wp-content/themes/offside/ /opt/offside/wp-content/themes/offside/
COPY demo/ /opt/offside/demo/
COPY container/php.ini /usr/local/etc/php/conf.d/offside.ini
RUN mkdir -p /opt/offside/.local \
    && php -r 'foreach (["mysqli","curl","openssl","gd","intl","mbstring","fileinfo","zip","dom"] as $e) { if (!extension_loaded($e)) { exit(1); } }' \
    && python3 -c 'import PIL, pikepdf, lxml.etree, ssl; print("Linux media worker dependencies available")' \
    && php container/check-package.php
ENTRYPOINT ["/bin/sh", "/opt/offside/container/entrypoint.sh"]
