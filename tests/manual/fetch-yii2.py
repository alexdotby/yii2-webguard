#!/usr/bin/env python
"""
Скачивает настоящий yii2 для probe-log-output.php.

Запуск:
    python tests/manual/fetch-yii2.py

Зачем отдельный скрипт: probe-log-output.php проверяет поведение
yii\\log\\Target (logVars, traceLevel, categories) на НАСТОЯЩЕМ фреймворке, а не
на имитации. Фреймворк большой (~19 МБ), в репозиторий не кладётся.

Куда кладётся: tests/manual/vendor-yii2/yii2-<версия>/framework
Этот каталог добавлен в .gitignore.

Почему не curl: на Windows curl собран со schannel и в этой среде падает с
«schannel: AcquireCredentialsHandle failed: SEC_E_NO_CREDENTIALS». Python
использует свой TLS-стек и работает.
"""

import io
import os
import ssl
import sys
import tarfile
import urllib.request

VERSION = "2.0.49"
URL = "https://github.com/yiisoft/yii2/archive/refs/tags/%s.tar.gz" % VERSION

HERE = os.path.dirname(os.path.abspath(__file__))
DEST = os.path.join(HERE, "vendor-yii2")


def main():
    os.makedirs(DEST, exist_ok=True)
    marker = os.path.join(DEST, "yii2-%s" % VERSION, "framework", "log", "Target.php")

    if os.path.isfile(marker):
        print("уже скачано: %s" % marker)
        return 0

    print("скачиваю %s" % URL)
    ctx = ssl._create_unverified_context()
    try:
        raw = urllib.request.urlopen(URL, context=ctx, timeout=180).read()
    except Exception as exc:
        sys.stderr.write("не удалось скачать: %s\n" % exc)
        return 1

    print("получено байт: %d" % len(raw))

    tf = tarfile.open(fileobj=io.BytesIO(raw), mode="r:gz")
    members = [
        n for n in tf.getnames()
        if "/framework/" in n and n.endswith(".php")
    ]
    print("php-файлов во framework: %d" % len(members))

    for name in members:
        tf.extract(name, DEST)

    if not os.path.isfile(marker):
        sys.stderr.write("после распаковки не найден %s\n" % marker)
        return 1

    print("готово: %s" % marker)
    print("теперь можно запускать:")
    print("    php tests/manual/probe-log-output.php")
    return 0


if __name__ == "__main__":
    sys.exit(main())
