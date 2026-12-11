fxTitle "Creating a symlink for public/immagini..."
rm -rf "${WEBROOT_DIR}immagini"
ln -s "${PROJECT_DIR}var/uploaded-assets/images/cache" "${WEBROOT_DIR}immagini"


wsuMysql -e "
  REVOKE ALL PRIVILEGES ON *.* FROM 'turbolab_it'@'localhost';
  GRANT ALL PRIVILEGES ON \`turbolab%\`.* TO 'turbolab_it'@'localhost';
  GRANT ALL PRIVILEGES ON \`tli1\`.* TO 'turbolab_it'@'localhost';
  GRANT RELOAD, PROCESS ON *.* TO 'turbolab_it'@'localhost';
  FLUSH PRIVILEGES;
"


fxTitle "Deploying next.turbolab.it (gateway-1)..."
if [ "$APP_ENV" = 'prod' ]; then
  bash "${WEBSTACKUP_SCRIPT_DIR}filesystem/proxyall-webroot-maker.sh"
else
  fxInfo "##$APP_ENV## is not prod. Skipping 🦘"
fi
