FROM mcr.microsoft.com/devcontainers/base:ubuntu-24.04

RUN apt-get update && export DEBIAN_FRONTEND=noninteractive \
    && apt-get install -y --no-install-recommends apache2 php-cli php-sqlite3 \
    && rm -rf /var/lib/apt/lists/* /var/www/html/index.html \
    && a2enmod cgi

# Apache を、ターミナルと同じユーザー（vscode）で動かす。
# root で動かすと、VS Code がポートを検出できず、管理画面を開くための通知が出ない
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/www-data/vscode/' /etc/apache2/envvars

COPY apache.conf /etc/apache2/sites-available/000-default.conf
