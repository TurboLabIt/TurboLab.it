#!/usr/bin/env bash
## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md
## 📚 https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md

source $(dirname $(readlink -f $0))/script_begin.sh
wsuSymfony console FilesHasher "$@"
wsuSymfony console FilesToArticles "$@"
wsuSymfony console FilesNotFound "$@"

wsuSymfony console ImagesToArticles "$@"
wsuSymfony console ImagesDelete "$@"
