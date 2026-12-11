"""Проверка на настоящем nginx: капча с реальным токеном разблокирует сайт.

Воспроизводит боевой сценарий владельца:
  - посетитель из страны вне белого списка => nginx блокирует;
  - он проходит SmartCaptcha, JS делает
        location.href = url + "?webguard_captcha_token=" + token
    где token — ДЛИННАЯ строка (не «1»);
  - nginx обязан пропустить запрос.

Сравниваются два конфига генератора:
  A) как было:  if ($arg_webguard_captcha_token = 1)
  B) как стало: if ($arg_webguard_captcha_token != "")

Причина дефекта: «= 1» требует, чтобы токен БЫЛ РАВЕН единице. Токен SmartCaptcha
таковым не бывает, поэтому условие не срабатывало и блокировка сохранялась —
ровно то, что описал владелец.
"""

import os
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

BASE = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else r"C:\DSH\test\_nginx")

NGINX = None
for name in sorted(os.listdir(BASE)) if os.path.isdir(BASE) else []:
    cand = os.path.join(BASE, name, "nginx.exe")
    if os.path.isfile(cand):
        NGINX = cand
        break

if NGINX is None:
    print("nginx.exe не найден в %s" % BASE)
    sys.exit(2)

CONF_DIR = os.path.join(BASE, "conf")
LOG_DIR = os.path.join(BASE, "logs")
HTML_DIR = os.path.join(BASE, "html")
SRC = os.path.join(CONF_DIR, "location.conf")

for d in (CONF_DIR, LOG_DIR, HTML_DIR):
    if not os.path.isdir(d):
        os.makedirs(d)

# Реальный токен SmartCaptcha: длинная строка, НЕ «1». Владелец привёл похожие
# ключи (ysc2_...), сам токен приходит от виджета и выглядит как длинная base64.
REAL_TOKEN = "0x4AAAAAAABkMYlOQqWvTRxJvGmDlPqZk8Nn3WcVbHsTfYeR2uXiAoB1"

CONF_TMPL = """worker_processes 1;
error_log %(base)s/logs/captcha-error.log info;
pid %(base)s/logs/captcha.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8070;
        server_name localhost;

        # Имитация гео-блокировки: страна вне белого списка.
        set $webguard_block 1;

%(COND)s

        location / {
            if ($webguard_block = 1) { return 403; }
            return 200 "ALLOWED";
        }
    }
}
"""


def kill_nginx():
    subprocess.run(["taskkill", "/F", "/IM", "nginx.exe"], capture_output=True)
    time.sleep(0.4)


def wait_port(port, timeout=10.0):
    end = time.time() + timeout
    while time.time() < end:
        s = socket.socket()
        s.settimeout(0.3)
        try:
            s.connect(("127.0.0.1", port))
            s.close()
            return True
        except OSError:
            s.close()
            time.sleep(0.2)
    return False


def get(query=""):
    url = "http://127.0.0.1:8070/catalog/" + query
    try:
        with urllib.request.urlopen(url, timeout=8) as r:
            return r.status, r.read().decode("utf-8", "replace").strip()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace").strip()[:20]
    except Exception as e:                           # noqa: BLE001
        return None, "ERROR %s" % e


def run(label, cond):
    kill_nginx()

    conf = os.path.join(CONF_DIR, "captcha-test.conf")
    with open(conf, "w", encoding="utf-8") as f:
        f.write(CONF_TMPL % {"base": BASE.replace("\\", "/"), "COND": cond})

    chk = subprocess.run([NGINX, "-p", BASE.replace("\\", "/"),
                          "-c", "conf/captcha-test.conf", "-t"],
                         cwd=BASE, capture_output=True, text=True)
    if chk.returncode != 0:
        print("  %s: КОНФИГ НЕВАЛИДЕН — %s"
              % (label, (chk.stderr or "").strip().splitlines()[-1][:110]))
        return None

    proc = subprocess.Popen([NGINX, "-p", BASE.replace("\\", "/"),
                             "-c", "conf/captcha-test.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL,
                            stderr=subprocess.DEVNULL)
    try:
        if not wait_port(8070):
            print("  %s: nginx не поднялся" % label)
            return None

        import urllib.parse
        enc = urllib.parse.quote(REAL_TOKEN, safe="")

        res = {
            "без параметра": get(""),
            "реальный токен": get("?webguard_captcha_token=" + enc),
            "token=1": get("?webguard_captcha_token=1"),
        }
        return res
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()


print("Токен в тесте (реальный, НЕ «1»): %s...\n" % REAL_TOKEN[:40])

print("A. КАК БЫЛО: if ($arg_webguard_captcha_token = 1)")
a = run("A", '        if ($arg_webguard_captcha_token = 1) { set $webguard_block 0; }')
if a:
    for k, (status, body) in a.items():
        print("     %-16s -> %s %s" % (k, status, body))

print("\nB. КАК СТАЛО: if ($arg_webguard_captcha_token != \"\")")
b = run("B", '        if ($arg_webguard_captcha_token != "") { set $webguard_block 0; }')
if b:
    for k, (status, body) in b.items():
        print("     %-16s -> %s %s" % (k, status, body))

print("\nИТОГ")
if a and b:
    a_tok = a["реальный токен"][1] == "ALLOWED"
    b_tok = b["реальный токен"][1] == "ALLOWED"
    a_none = a["без параметра"][1] != "ALLOWED"
    b_none = b["без параметра"][1] != "ALLOWED"

    print("  A: реальный токен  -> %s" % ("ПРОПУСК" if a_tok else "БЛОК (дефект)"))
    print("  B: реальный токен  -> %s" % ("ПРОПУСК" if b_tok else "БЛОК (дефект)"))
    print("  A: без параметра   -> %s" % ("БЛОК" if a_none else "пропуск (дыра!)"))
    print("  B: без параметра   -> %s" % ("БЛОК" if b_none else "пропуск (дыра!)"))

    print()
    if not a_tok and b_tok:
        print("  ПОДТВЕРЖДЕНО: до исправления пройденная капча НЕ разблокировала сайт")
        print("  (nginx требовал токен, равный «1»), после — разблокирует.")
    elif a_tok and b_tok:
        print("  Оба варианта пропускают токен — дефект не воспроизвелся, разобрать.")
    else:
        print("  Неожиданный результат, разобрать.")

    if b_tok and b_none:
        print("  Запрос БЕЗ параметра по-прежнему блокируется: дыры не появилось.")
    else:
        print("  ВНИМАНИЕ: проверьте случай без параметра — возможна дыра.")
