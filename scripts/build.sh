#!/usr/bin/env bash
# 🪄 Based on https://github.com/TurboLabIt/webstackup/blob/master/my-app-template/scripts/build.sh

source $(dirname $(readlink -f $0))/script_begin.sh
source "${WEBSTACKUP_SCRIPT_DIR}node.js/webpack_build.sh"

## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/brand.md
bash "${SCRIPT_DIR}logo-manager.sh" || fxCatastrophicError "LogoManager failed: the logo may be the wrong one, or missing. Scroll up for its error"

source "${SCRIPT_DIR}script_end.sh"
