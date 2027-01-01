#!/usr/bin/env bash
# 🪄 Based on https://github.com/TurboLabIt/webstackup/blob/master/my-app-template/scripts/build.sh

source $(dirname $(readlink -f $0))/script_begin.sh

## Node.js: the version in webstackup.conf, which only the server's installer reads. Without it webpack_build.sh leaves alone the copy in
## /usr/local/bin, which hides the one that apt updates and stays at the version of the day the server was installed
NODEJS_VER=$(source "${PROJECT_DIR}config/custom/webstackup.conf" && echo "${NODEJS_VER}")

source "${WEBSTACKUP_SCRIPT_DIR}node.js/webpack_build.sh"

## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/brand.md
bash "${SCRIPT_DIR}logo-manager.sh" || fxCatastrophicError "LogoManager failed: the logo may be the wrong one, or missing. Scroll up for its error"

source "${SCRIPT_DIR}script_end.sh"
