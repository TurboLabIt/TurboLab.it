#!/usr/bin/env bash
## Claude Security (the claude-security plugin) writes each report in CLAUDE-SECURITY-<timestamp>/, in the folder
## Claude Code was started in, the root of the repository, and has no setting to choose another one.
## At every session's start and end (.claude/settings.json) this moves each finished report into .claude/security-scan/,
## which git ignores, once nothing has touched it for an hour.
##
## It leaves in place what a job may still need where it is: a report not finished yet (no CLAUDE-SECURITY-RESULTS.md:
## a scan stopped half-way resumes only from its own folder), a working folder of the plugin's inside it
## (.claude-security-run/ for a scan or a triage, .work/ for an attack surface analysis, scratch-*/ for patches being
## made), and anything changed in the last hour (a report still being redacted, patches being written).

ROOT_DIR=$(cd "$(dirname "$0")/../.." && pwd) || exit 0
TARGET_DIR="${ROOT_DIR}/.claude/security-scan"

for REPORT_DIR in "${ROOT_DIR}"/CLAUDE-SECURITY-[0-9]*; do

  if [ ! -d "${REPORT_DIR}" ] || [ -L "${REPORT_DIR}" ] || [ ! -f "${REPORT_DIR}/CLAUDE-SECURITY-RESULTS.md" ]; then
    continue
  fi

  BUSY=$(find "${REPORT_DIR}" \( -name .claude-security-run -o -name .work -o -name 'scratch-*' -o -mmin -60 \) -print -quit)
  if [ -n "${BUSY}" ] || [ -e "${TARGET_DIR}/${REPORT_DIR##*/}" ]; then
    continue
  fi

  mkdir -p "${TARGET_DIR}" && mv "${REPORT_DIR}" "${TARGET_DIR}/"
done

exit 0
