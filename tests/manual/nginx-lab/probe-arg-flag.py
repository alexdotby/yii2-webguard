"""Проверка: как nginx сопоставляет GET-параметр — наличие vs значение.

Дефект: генератор ставил

    if ($arg_webguard_captcha_token = 1) {

то есть требовал, чтобы токен БЫЛ РАВЕН единице. Настоящий токен SmartCaptcha —
длинная строка, поэтому условие никогда не выполнялось: капча пройдена, токен в
URL есть, но nginx продолжает блокировать. В Joomla-эталоне было
`if ($arg_webguard_captcha_token) {` — проверка НАЛИЧИЯ.

То же касается UTM и click-id: `?utm_source=google` не равно 1.

Проба сравнивает на настоящем nginx три формы условия и показывает, при каких
значениях параметра срабатывает сброс блокировки:

    A) if ($arg_token = 1)      — как было (сломано)
    B) if ($arg_token)          — как в Joomla-эталоне
    C) if ($arg_token != "")    — проверка непустого значения

Отдельно проверяется p=0: 'if ($arg_token)' считает "0" ЛОЖЬЮ (в nginx пустое и
"0" — ложь), а '!= ""' — истиной. Это важно для согласия с PHP, где
RequestContext::param() сравнивается с ''.
"""

import os
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

DEFAULT_BASE = r"C:\DSH\test\_nginx"
BASE = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else DEFAULT_BASE)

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

for d in (CONF_DIR, LOG_DIR, HTML_DIR):
    if not os.path.isdir(d):
        os.makedirs(d)

for name, body in (("index.html", "SITE OK\n"),
                   ("webguard-blocked.html", "BLOCKED PAGE\n")):
    p = os.path.join(HTML_DIR, name)
    if not os.path.isfile(p):
        with open(p, "w", encoding="utf-8") as f:
            f.write(body)

# Конфиг: $webguard_block выставляется в 1 (имитация гео-блокировки), затем
#条件 сбрасывает его в 0 при совпадении. Тело ответа показывает итог.
TEMPLATE = """worker_processes 1;
error_log %(base)s/logs/argtest-error.log info;
pid %(base)s/logs/argtest.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8071;
        server_name localhost;

        # Имитация «заблокирован гео».
        set $webguard_block 1;

        %(cond)s

        location / {
            if ($webguard_block = 1) { return 403; }
            return 200 "ALLOWED";
        }
    }
}
"""

CONDS = {
    "A: if ($arg_token = 1)": "if ($arg_token = 1) { set $webguard_block 0; }",
    "B: if ($arg_token)": "if ($arg_token) { set $webguard_block 0; }",
    'C: if ($arg_token != "")': 'if ($arg_token != "") { set $webguard_block 0; }',
}

CASES = [
    ("нет параметра", ""),
    ("token=1", "?token=1"),
    ("token=abc123xyz", "?token=abc123xyz"),
    ("token=0", "?token=0"),
]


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


def request(path):
    url = "http://127.0.0.1:8071/" + path
    try:
        with urllib.request.urlopen(url, timeout=8) as r:
            return r.status, r.read().decode("utf-8", "replace").strip()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace").strip()[:24]
    except Exception as e:                           # noqa: BLE001
        return None, "ERROR %s" % e


results = {}
base_arg = BASE.replace("\\", "/")

for label, cond in CONDS.items():
    kill_nginx()
    conf = os.path.join(CONF_DIR, "argtest.conf")
    with open(conf, "w", encoding="utf-8") as f:
        f.write(TEMPLATE % {"base": base_arg, "cond": cond})

    chk = subprocess.run([NGINX, "-p", base_arg, "-c", "conf/argtest.conf", "-t"],
                         cwd=BASE, capture_output=True, text=True)
    if chk.returncode != 0:
        print("%-28s КОНФИГ НЕВАЛИДЕН: %s"
              % (label, (chk.stderr or "").strip().splitlines()[-1][:110]))
        results[label] = None
        continue

    proc = subprocess.Popen([NGINX, "-p", base_arg, "-c", "conf/argtest.conf",
                             "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL,
                            stderr=subprocess.DEVNULL)
    try:
        if not wait_port(8071):
            print("%-28s nginx не поднялся" % label)
            results[label] = None
            continue

        row = {}
        for name, qs in CASES:
            status, body = request("index.html" + qs)
            row[name] = "ALLOWED" if body == "ALLOWED" else "BLOCKED(%s)" % status
        results[label] = row
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()

print("\n%-26s | %-14s | %-16s | %-9s" % ("условие", "нет параметра", "token=abc123", "token=1"))
print("-" * 78)
for label in CONDS:
    row = results.get(label)
    if row is None:
        print("%-26s | (не проверено)" % label)
        continue
    print("%-26s | %-14s | %-16s | %-9s"
          % (label, row["нет параметра"], row["token=abc123xyz"], row["token=1"]))

print("\nПОДРОБНО (все случаи):")
for label in CONDS:
    row = results.get(label)
    if row is None:
        continue
    print("  " + label)
    for name, _ in CASES:
        print("      %-16s -> %s" % (name, row[name]))

print("\nВЫВОД")
a = results.get("A: if ($arg_token = 1)")
b = results.get("B: if ($arg_token)")
c = results.get('C: if ($arg_token != "")')

if a and b:
    print("  A (как было): 'token=abc123' -> %s" % a["token=abc123xyz"])
    print("  B (как в Joomla): 'token=abc123' -> %s" % b["token=abc123xyz"])
    if a["token=abc123xyz"].startswith("BLOCKED") and b["token=abc123xyz"] == "ALLOWED":
        print("  ПОДТВЕРЖДЕНО: условие '= 1' не пропускает реальный токен.")
        print("  Именно поэтому после капчи блокировка сохранялась.")

if b and c:
    print("\n  'token=0': B -> %s, C -> %s" % (b["token=0"], c["token=0"]))
    if b["token=0"].startswith("BLOCKED") and c["token=0"] == "ALLOWED":
        print("  Различие: 'if ($arg_x)' считает \"0\" ложью (как и пустое значение),")
        print("  а '!= \"\"' — истиной. PHP-сторона сравнивает с '' (param() !== ''),")
        print("  поэтому случай 'x=0' у B и C расходится с PHP по-разному.")
