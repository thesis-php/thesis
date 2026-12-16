FROM php:8.6-cli AS source

FROM source AS dependencies
COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer
WORKDIR /app
COPY --from=checkout /packages /sources/packages
COPY --from=checkout /vendor/psr/clock /sources/vendor/psr/clock
COPY --from=checkout /vendor/symfony/polyfill-php84 /sources/vendor/symfony/polyfill-php84
COPY --from=checkout /composer.lock /sources/composer.lock
COPY composer.json probe.php ./
RUN php -r '$manifest = json_decode(file_get_contents("composer.json"), true); \
    $lock = json_decode(file_get_contents("/sources/composer.lock"), true); \
    $versions = array_column($lock["packages"], "version", "name"); \
    foreach (glob("/sources/packages/*/composer.json") as $file) { \
        $versions[json_decode(file_get_contents($file), true)["name"]] = "dev-main"; \
    } \
    foreach (["/sources/packages/*", "/sources/vendor/*/*"] as $path) { \
        $manifest["repositories"][] = ["type" => "path", "url" => $path, \
            "options" => ["symlink" => false, "versions" => $versions]]; \
    } \
    $manifest["repositories"][] = ["packagist.org" => false]; \
    $manifest["minimum-stability"] = "dev"; \
    file_put_contents("composer.json", json_encode($manifest));' \
    && COMPOSER_DISABLE_NETWORK=1 composer install --no-dev --no-interaction \
    && php -d auto_prepend_file=/app/vendor/autoload.php probe.php

FROM --platform=linux/amd64 emscripten/emsdk:4.0.10 AS compiler
WORKDIR /build
COPY --from=source /usr/src/php.tar.xz /tmp/php.tar.xz
RUN tar -xJf /tmp/php.tar.xz --strip-components=1
COPY fibers.patch /tmp/
RUN patch -p1 < /tmp/fibers.patch
RUN sed -i '/^#ifndef HAVE_REALLOCARRAY$/a #define reallocarray php_glob_reallocarray' main/php_glob.c
RUN emconfigure ./configure --build=x86_64-pc-linux-gnu --host=wasm32-unknown-emscripten \
    --disable-all --enable-cli --disable-cgi --disable-phpdbg --without-pear --without-pcre-jit \
    --disable-opcache-jit --disable-zend-signals --disable-zend-max-execution-timers CFLAGS="-O0 -g0"
COPY --from=dependencies /app /app
COPY platform.c /tmp/
RUN mkdir /site && emmake make -j8 sapi/cli/php \
    BUILD_CLI='$(CC) $(PHP_GLOBAL_OBJS:.lo=.o) $(PHP_BINARY_OBJS:.lo=.o) $(PHP_CLI_OBJS:.lo=.o) \
    /tmp/platform.c -sASYNCIFY -sSTACK_SIZE=4MB -sALLOW_MEMORY_GROWTH=1 -sEXIT_RUNTIME=1 \
    -sENVIRONMENT=worker,node --embed-file /app@/app -o /site/php.js'

# The generated PHP scanners exceed V8's local-variable limit after Asyncify.
RUN /emsdk/upstream/bin/wasm-opt /site/php.wasm --mvp-features --enable-bulk-memory \
    --enable-bulk-memory-opt --enable-call-indirect-overlong --enable-multivalue --enable-mutable-globals \
    --enable-nontrapping-float-to-int --enable-reference-types --enable-sign-ext \
    --simplify-locals --vacuum --reorder-locals --optimize-stack-ir -o /site/browser.wasm \
    && mv /site/browser.wasm /site/php.wasm \
    && node -e "new WebAssembly.Module(require('fs').readFileSync('/site/php.wasm'))"

FROM scratch
COPY --from=compiler /site /
COPY index.html worker.js /
