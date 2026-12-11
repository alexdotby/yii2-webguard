"""Куку _bypass nginx не видит: сравнение с "1" не работает.

Воспроизводит боевой сценарий владельца после исправления токена капчи:
редирект на ?webguard_captcha_token=... уже проходит, но NginxSync-конфиг
продолжает блокировать последующие запросы, потому что кука _bypass «не видна».

Причина. Response::sendCookies() ПОДПИСЫВАЕТ значение куки, если включена
валидация (по умолчанию):

    if ($expire != 1 && isset($validationKey)) {
        $value = Security::hashData(serialize([$cookie->name, $value]), $key);
    }

Поэтому браузер хранит НЕ '1', а длинную подпись (около 100 символов).
Конфиг же проверяет

    if ($cookie__bypass = "1") { set $webguard_block 0; }

то есть ждёт ровно '1' — условие не выполняется никогда, и кука в nginx
бесполезна. Значение берётся НЕ хардкодом: его печатает
tests/manual/probe-cookie-value.php в out/cookie-value.json, иначе проба
проверяла бы выдуманную строку.

Сравниваются три варианта условия на настоящем nginx:
  A) if ($cookie__bypass = "1")     — как было (сломано)
  B) if ($cookie__bypass != "")     — как стало
  C) if ($cookie__bypass)           — тоже «наличие», но "0" считается ложью
"""

import json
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

for d in (CONF_DIR, LOG_DIR):
    if not os.path.isdir(d):
        os.makedirs(d)

# Настоящее значение куки — из пробы на реальном yii2.
JSON_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                         "..", "out", "cookie-value.json")
JSON_PATH = os.path.normpath(JSON_PATH)

if not os.path.isfile(JSON_PATH):
    print("Нет %s" % JSON_PATH)
    print("Сначала: php tests/manual/probe-cookie-value.php")
    sys.exit(2)

with open(JSON_PATH, encoding="utf-8") as f:
    data = json.load(f)

REAL = data["sent_value"]
RAW = data["raw_value"]

TEMPLATE = """worker_processes 1;
error_log %(base)s/logs/cookie-error.log info;
pid %(base)s/logs/cookie.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8069;
        server_name localhost;

        # Имитация гео-блокировки.
        set $webguard_block 1;

        %(cond)s

        location / {
            if ($webguard_block = 1) { return 403; }
            return 200 "ALLOWED";
        }
    }
}
"""

CONDS = [
    ("A: = \"1\" (как было)", 'if ($cookie__bypass = "1") { set $webguard_block 0; }'),
    ('B: != "" (как стало)', 'if ($cookie__bypass != "") { set $webguard_block 0; }'),
    ("C: if ($cookie__bypass)", "if ($cookie__bypass) { set $webguard_block 0; }"),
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


def get(cookie_value=None):
    """Запрос с кукой _bypass (или без неё)."""
    url = "http://127.0.0.1:8069/index.html"
    req = urllib.request.Request(url)
    if cookie_value is not None:
        req.add_header("Cookie", "_bypass=" + cookie_value)
    try:
        with urllib.request.urlopen(req, timeout=8) as r:
            return r.status, r.read().decode("utf-8", "replace").strip()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace").strip()[:20]
    except Exception as e:                           # noqa: BLE001
        return None, "ERROR %s" % e


def run(cond):
    kill_nginx()

    conf = os.path.join(CONF_DIR, "cookie-test.conf")
    with open(conf, "w", encoding="utf-8") as f:
        f.write(TEMPLATE % {"base": BASE.replace("\\", "/"), "cond": cond})

    chk = subprocess.run([NGINX, "-p", BASE.replace("\\", "/"),
                          "-c", "conf/cookie-test.conf", "-t"],
                         cwd=BASE, capture_output=True, text=True)
    if chk.returncode != 0:
        return None

    proc = subprocess.Popen([NGINX, "-p", BASE.replace("\\", "/"),
                             "-c", "conf/cookie-test.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL,
                            stderr=subprocess.DEVNULL)
    try:
        if not wait_port(8069):
            return None
        return {
            "нет куки": get(None),
            "подпись Yii": get(REAL),
            "сырое '1'": get(RAW),
        }
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()


print("Значение, которое реально хранит браузер (подпись Yii):")
print("  %s..." % REAL[:60])
print("  длина: %d символов\n" % len(REAL))

results = {}
for label, cond in CONDS:
    results[label] = run(cond)

print("%-24s | %-10s | %-12s | %-10s" % ("условие", "нет куки", "подпись Yii", "сырое '1'"))
print("-" * 70)
for label, _ in CONDS:
    r = results[label]
    if r is None:
        print("%-24s | (конфиг невалиден)" % label)
        continue
    print("%-24s | %-10s | %-12s | %-10s" % (
        label,
        "БЛОК" if r["нет куки"][1] != "ALLOWED" else "пропуск",
        "ПРОПУСК" if r["подпись Yii"][1] == "ALLOWED" else "БЛОК",
        "ПРОПУСК" if r["сырое '1'"][1] == "ALLOWED" else "БЛОК",
    ))

print("\nВЫВОД")
a = results.get('A: = "1" (как было)')
b = results.get('B: != "" (как стало)')

if a and b:
    a_sig = a["подпись Yii"][1] == "ALLOWED"
    b_sig = b["подпись Yii"][1] == "ALLOWED"

    if not a_sig and b_sig:
        print("  ПОДТВЕРЖДЕНО: с условием '= \"1\"' подпись Yii НЕ пропускается —")
        print("  именно поэтому nginx «не видит» куку после капчи.")
        print("  С '!= \"\"' подпись пропускается.")
    elif a_sig and b_sig:
        print("  Оба варианта пропускают подпись — разобрать.")
    else:
        print("  Неожиданный результат — разобрать.")

    if b["нет куки"][1] != "ALLOWED":
        print("  Без куки запрос по-прежнему блокируется: дыры нет.")
    else:
        print("  ВНИМАНИЕ: без куки запрос прошёл — это дыра.")

    print("\n  Почему '!= \"\"' безопасно: nginx НЕ МОЖЕТ проверить подпись —")
    print("  ключ есть только у PHP. Подделанная кука пройдёт nginx, но PHP")
    print("  отвергнет её (Request::loadCookies отбрасывает значение без")
    print("  валидной подписи) и заблокирует запрос своим конвейером.")
    print("  Проверка: php tests/manual/probe-cookie-value.php")
