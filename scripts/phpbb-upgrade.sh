#!/usr/bin/env bash

source $(dirname $(readlink -f $0))/script_begin.sh

fxLink ${PROJECT_DIR}config/custom/phpbb-upgrader.conf /etc/turbolab.it/phpbb-upgrader-turbolab.it.conf

bash /usr/local/turbolab.it/phpbb-upgrader/phpbb-upgrader.sh turbolab.it
bash ${SCRIPT_DIR}cache-clear.sh
