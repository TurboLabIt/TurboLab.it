#!/usr/bin/env bash
# 🪄 Based on https://github.com/TurboLabIt/webstackup/blob/master/my-app-template/scripts/cache-clear.sh

source $(dirname $(readlink -f $0))/script_begin.sh

if [ "$APP_ENV" == "dev" ]; then

  fxHeader "Special DEV handling..."

  fxLink ${PROJECT_DIR}config/custom/dev/nginx-dev0.conf /etc/nginx/conf.d/turbolab.it-dev0.conf
  fxLink ${PROJECT_DIR}config/custom/zzmysqldump.conf /etc/turbolab.it/zzmysqldump.profile.turbolab.it.conf
  sudo cp ${PROJECT_DIR}config/custom/dev/mysql-custom.conf /etc/mysql/mysql.conf.d/96-turbolab.it-dev.cnf

  sudo rm -f /etc/ImageMagick-7/policy.xml && sudo cp ${PROJECT_DIR}config/custom/imagemagick-policy.xml /etc/ImageMagick-7/policy.xml && \
    sudo chown root:root "/etc/ImageMagick-7/policy.xml" && sudo chmod u=rw,go=r "/etc/ImageMagick-7/policy.xml"

  sudo rm -rf /etc/php/${PHP_VER}/fpm/conf.d/90-turbolab.it.ini
  sudo cp ${PROJECT_DIR}config/custom/php-custom.ini /etc/php/${PHP_VER}/fpm/conf.d/90-turbolab.it.ini
  sudo sed -i 's/display_errors = off/display_errors = on/; s/display_startup_errors = off/display_startup_errors = on/' /etc/php/${PHP_VER}/fpm/conf.d/90-turbolab.it.ini

  fxLink /etc/php/${PHP_VER}/fpm/conf.d/90-turbolab.it.ini /etc/php/${PHP_VER}/cli/conf.d/90-turbolab.it.ini
  fxLink ${PROJECT_DIR}config/custom/php-custom-cli.ini /etc/php/${PHP_VER}/cli/conf.d/95-turbolab.it-cli.ini
  sudo rm -f /etc/php/${PHP_VER}/fpm/conf.d/30-webstackup-opcache.ini
  sudo cp ${PROJECT_DIR}config/custom/dev/php-fpm-pool.conf /etc/php/${PHP_VER}/fpm/pool.d/zzz_turbolab.it-dev.conf

  fxTitle "Removing composer stuff to trigger an update..."
  sudo rm -rf ${PROJECT_DIR}.env.local.php ${PROJECT_DIR}vendor ${PROJECT_DIR}composer.lock

  source ${SCRIPT_DIR}deploy_moment_030.sh
fi

### SYMFONY console cache:clear ###
wsuSourceFrameworkScript cache-clear "$@"


if [ "$APP_ENV" != "dev" ]; then

    fxTitle "Re-stop nginx and PHP ${PHP_VER} FPM to deal with the forum..."
    sudo service nginx stop
    sudo service php${PHP_VER}-fpm stop
fi


fxTitle "Setting up the images cache folder..."
sudo rm -rf ${PROJECT_DIR}var/uploaded-assets/images/cache
sudo mkdir -p ${PROJECT_DIR}var/uploaded-assets/images/cache

fxTitle "Setting up the var folder..."
sudo chown webstackup:www-data ${PROJECT_DIR}var -R
sudo chmod ug=rwX,o=rX ${PROJECT_DIR}var -R

fxTitle "Setting up HTMLpurifier cache folder..."
sudo chmod 775 "${PROJECT_DIR}vendor/ezyang/htmlpurifier/library/HTMLPurifier/DefinitionCache/Serializer" -R

fxTitle "Locking down encryptor key files (www-data, 0600)..."
# var/ above is chowned to *:www-data and chmod'd o=rX (world-readable) — re-lock the secret keys.
# PHP ${PHP_VER} FPM runs as www-data, so we make it the owner and keep 0600 (no group/other access).
if [ -d "${PROJECT_DIR}var/encryptor" ]; then
  sudo chown www-data:www-data "${PROJECT_DIR}var/encryptor" -R
  sudo chmod 0700 "${PROJECT_DIR}var/encryptor"
  sudo find "${PROJECT_DIR}var/encryptor" -type f -name '*.key' -exec chmod 0600 {} +
fi

fxTitle "Locking down the YouTube authorization (www-data, 0600)..."
# 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md
if [ -d "${PROJECT_DIR}var/youtube" ]; then
  sudo chown www-data:www-data "${PROJECT_DIR}var/youtube" -R
  sudo chmod 0700 "${PROJECT_DIR}var/youtube"
  sudo find "${PROJECT_DIR}var/youtube" -type f -exec chmod 0600 {} +
fi

fxTitle "Locking down the LinkedIn authorization (webstackup + www-data)..."
# two users need it, so not 0600 as the ones above: the cron shares and renews the token as webstackup, PHP ${PHP_VER} FPM
# stores a new authorization as www-data. var/ above has made them owner and group, both with write access
if [ -d "${PROJECT_DIR}var/messenger" ]; then
  sudo chmod o= "${PROJECT_DIR}var/messenger" -R
fi


fxTitle "Setting forum base owner and permissions..."
sudo chown webstackup:www-data ${WEBROOT_DIR}forum -R
sudo chmod ug=rwX,o=rX ${WEBROOT_DIR}forum -R

fxTitle "ext/turbolabit link..."
# 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md
sudo rm -rf "${WEBROOT_DIR}forum/ext/turbolabit"
fxLink "${PROJECT_DIR}src/Forum/ext-turbolabit" "${WEBROOT_DIR}forum/ext/turbolabit"

fxTitle "Granting writing permission to the ForumIntegrationBuilder output folder..."
sudo chmod ugo= "${PROJECT_DIR}src/Forum/ext-turbolabit/forumintegration/styles/" -R
sudo chmod ugo=rwX "${PROJECT_DIR}src/Forum/ext-turbolabit/forumintegration/styles/" -R


if [ "$APP_ENV" == "dev" ]; then

  # before ForumIntegrationBuilder: on dev it runs as the developer, who can't write var/log/dev.log while var/ is
  # webstackup's (above), so it would die at its first log line, leaving the forum the files of the previous build
  fxTitle "chown dev..."
  sudo chown $(logname):www-data "${PROJECT_DIR}" -R
  sudo chmod ugo= "${PROJECT_DIR}" -R
  sudo chmod ugo=rwX "${PROJECT_DIR}" -R

  # the tests build images as the developer: without setgid their folders get the developer's group, and the site, which
  # runs as www-data, can't write in them (every image it has to build there answers 500)
  sudo chmod g+s "${PROJECT_DIR}var/uploaded-assets/images/cache"
fi


## GENERATING THE EXT FILES FROM TWIG
wsuSymfony console ForumIntegrationBuilder


fxTitle "🧹 Deleting the forum cache folder..."
sudo rm -rf "${WEBROOT_DIR}forum/cache/production"

fxTitle "💬 Clearing phpBB cache via phpBB CLI..."
bash ${SCRIPT_DIR}phpbb-cli.sh cache:purge


if [ "$APP_ENV" == "dev" ]; then

  fxTitle "Replacing vendor/turbolabit with a symlink..."
  sudo rm -rf ${PROJECT_DIR}vendor/turbolabit/*
  fxLink ${PROJECT_DIR}../php-packages/php-encryptor ${PROJECT_DIR}vendor/turbolabit/php-encryptor
  fxLink ${PROJECT_DIR}../php-packages/php-foreachable ${PROJECT_DIR}vendor/turbolabit/php-foreachable
  fxLink ${PROJECT_DIR}../php-packages/php-symfony-basecommand ${PROJECT_DIR}vendor/turbolabit/php-symfony-basecommand
  fxLink ${PROJECT_DIR}../php-packages/php-symfony-messenger ${PROJECT_DIR}vendor/turbolabit/php-symfony-messenger
  fxLink ${PROJECT_DIR}../php-packages/php-traits ${PROJECT_DIR}vendor/turbolabit/php-traits
  fxLink ${PROJECT_DIR}../php-packages/php-symfony-service-entity-plus-bundle ${PROJECT_DIR}vendor/turbolabit/service-entity-plus-bundle
  fxLink ${PROJECT_DIR}../php-packages/php-symfony-paginator ${PROJECT_DIR}vendor/turbolabit/paginatorbundle
  echo ""
  ls -l --color=always ${PROJECT_DIR}vendor/turbolabit

else

  fxTitle "Final restart of PHP ${PHP_VER} FPM and nginx..."
  sudo service php${PHP_VER}-fpm restart
  sudo service nginx restart
fi


# the reindex stays last: if Meilisearch is down, its error is the last thing on the screen
bash "${SCRIPT_DIR}sitemap-generate.sh"
bash "${SCRIPT_DIR}reindex.sh"
