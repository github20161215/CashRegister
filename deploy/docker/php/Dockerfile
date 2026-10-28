# Yii2 后端运行环境（PHP-FPM 8.3）
# 扩展：pdo_mysql / mbstring / intl / gd / zip / opcache / fileinfo / redis(phpredis)
FROM php:8.3-fpm-alpine

ENV TZ=Asia/Shanghai

# 国内 ECS 构建加速：把 Alpine 官方源换成清华镜像（阿里云源大文件易卡，Tuna 带宽更稳）
RUN sed -i 's/dl-cdn.alpinelinux.org/mirrors.tuna.tsinghua.edu.cn/g' /etc/apk/repositories

RUN set -eux; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS oniguruma-dev libzip-dev libpng-dev freetype-dev libjpeg-turbo-dev icu-dev; \
    apk add --no-cache tzdata oniguruma libzip libpng freetype libjpeg-turbo icu-libs; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring intl gd zip opcache fileinfo; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    apk del --no-network .build-deps; \
    rm -rf /tmp/pear

COPY conf.d/zz-prod.ini /usr/local/etc/php/conf.d/zz-prod.ini
COPY prepend.php /usr/local/etc/php/prepend.php
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /app

EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
# 显式指定主进程（基础镜像的 CMD 未继承，缺失会导致 entrypoint 末尾 exec 空参、容器退出0并反复重启）
CMD ["php-fpm"]
