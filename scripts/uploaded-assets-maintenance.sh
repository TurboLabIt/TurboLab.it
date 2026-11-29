#!/usr/bin/env bash
## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md
## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md

source $(dirname $(readlink -f $0))/script_begin.sh

## each command runs whatever the ones before it did (cron ignores the exit code, and its log has the errors), and the
## script exits 1 if any of them failed: its exit code used to be the last command's, so a failure before went unseen
FAILED_COMMANDS=

for COMMAND in \
  FilesHasher FilesToArticles FilesNotFound \
  ImagesToArticles ImagesDelete
do
  wsuSymfony console "${COMMAND}" "$@"
  EXIT_CODE=$?

  if [ "${EXIT_CODE}" -ne 0 ]; then
    FAILED_COMMANDS="${FAILED_COMMANDS}${FAILED_COMMANDS:+, }${COMMAND} (exit ${EXIT_CODE})"
  fi
done

if [ -n "${FAILED_COMMANDS}" ]; then

  fxMessage "🛑 Failed: ${FAILED_COMMANDS}"
  exit 1
fi
