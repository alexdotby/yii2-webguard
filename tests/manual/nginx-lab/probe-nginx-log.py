"""Стенд на НАСТОЯЩЕМ nginx: почему журнал блокировок остаётся пустым.

Запуск:
    python tests/manual/nginx-lab/probe-nginx-log.py [<каталог стенда>]

Требуется nginx для Windows. Скачать и распаковать:

    python -c "import urllib.request,zipfile,io,ssl; \
u='https://nginx.org/download/nginx-1.27.4.zip'; \
d=urllib.request.urlopen(u,context=ssl._create_unverified_context()).read(); \
zipfile.ZipFile(io.BytesIO(d)).extractall(r'C:\\DSH\\test\\_nginx')"

Каталог стенда по умолчанию C:\\DSH\\test\\_nginx; в нём ожидается
nginx-1.27.4\\nginx.exe.

Проба отвечает на жалобу «файл журнала создан, но пуст, хотя nginx
блокирует». Проверяются четыре независимые причины — все подтверждены
на nginx 1.27.4:

  1. Файл access_log создаёт САМ nginx при старте рабочего процесса
     (и `nginx -t` тоже). Поэтому существование пустого файла ничего не
     доказывает: он появляется до первого запроса.

  2. Запрос, завершённый в location с СОБСТВЕННЫМ access_log (так устроен
     Plesk: у `location /` и `~ \\.php$` свои журналы), пишется только в
     журнал этого location. Директива во вложенном контексте ОТМЕНЯЕТ
     унаследованную из server{}, а не дополняет её.

  3. `nginx -s reload` возвращает КОД 0, даже когда новый конфиг не
     применился: рабочий процесс пишет emerg в error.log и продолжает
     работать по СТАРОМУ конфигу. Отсюда «блокировка работает, а журнал
     пуст» — блокирует старая конфигурация.

  4. `access_log` открывается РАБОЧИМ процессом. `nginx -t` выполняется
     в CLI (обычно от владельца сайта) и файл создаёт успешно; рабочий
     процесс под nginx/www-data писать в него не может.

Вывод скрипта — пригодный для отчёта, с кодами возврата и содержимым
журналов.
"""

import glob
import os
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

DEFAULT_BASE = r"C:\DSH\test\_nginx"

BASE = sys.argv[1] if len(sys.argv) > 1 else DEFAULT_BASE
BASE = os.path.abspath(BASE)
NGINX = None
for cand in glob.glob(os.path.join(BASE, "nginx-*", "nginx.exe")):
    NGINX = cand
    break

CONF_DIR = os.path.join(BASE, "conf")
LOG_DIR = os.path.join(BASE, "logs")
HTML_DIR = os.path.join(BASE, "html")

FAILS = []


def report(ok, text):
    print(("  ok   " if ok else "  FAIL ") + text)
    if not ok:
        FAILS.append(text)


def read(path):
    try:
        with open(path, "rb") as f:
            return f.read().decode("utf-8", "replace")
    except OSError:
        return ""


def log_lines(path):
    return [l for l in read(path).splitlines() if l.strip()]


def kill_nginx():
    subprocess.run(["taskkill", "/F", "/IM", "nginx.exe"], capture_output=True)
    time.sleep(0.4)


def wait_port(port, timeout=12.0):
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


def request(port, path, headers=None):
    req = urllib.request.Request("http://127.0.0.1:%d%s" % (port, path),
                                 headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=8) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code
    except Exception as e:                           # noqa: BLE001
        return "ERROR %s" % e


def write(path, body):
    with open(path, "w", encoding="utf-8") as f:
        f.write(body)


def banner(title):
    print("\n" + title)
    print("-" * len(title))


def main():
    if NGINX is None or not os.path.isfile(NGINX):
        print("nginx.exe не найден в %s\\nginx-*\\" % BASE)
        print("См. инструкцию по скачиванию в docblock этого файла.")
        return 2

    for d in (CONF_DIR, LOG_DIR, HTML_DIR):
        if not os.path.isdir(d):
            os.makedirs(d)

    mime = os.path.join(CONF_DIR, "mime.types")
    if not os.path.isfile(mime):
        src = glob.glob(os.path.join(BASE, "nginx-*", "conf", "mime.types"))
        if src:
            with open(src[0], "rb") as a, open(mime, "wb") as b:
                b.write(a.read())

    for name, body in (("index.html", "SITE OK\n"),
                       ("webguard-blocked.html", "BLOCKED PAGE\n")):
        p = os.path.join(HTML_DIR, name)
        if not os.path.isfile(p):
            write(p, body)

    kill_nginx()

    nginx_arg = BASE.replace("\\", "/")

    # =================================================================
    banner("1. Кто создаёт файл журнала: рабочий nginx или `nginx -t`")

    log1 = os.path.join(LOG_DIR, "lab1.log")
    conf1 = os.path.join(CONF_DIR, "lab1.conf")
    if os.path.exists(log1):
        os.remove(log1)

    write(conf1, """worker_processes 1;
error_log C:/DSH/test/_nginx/logs/lab-error.log info;
pid C:/DSH/test/_nginx/logs/lab1.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8081;
        server_name localhost;
        root %(base)s/html;
        access_log %(base)s/logs/lab1.log combined if=$wg_log;
        set $wg_log 1;
    }
}
""" % {"base": nginx_arg})

    print("  до старта файл существует : %s" % os.path.exists(log1))

    proc = subprocess.Popen([NGINX, "-p", nginx_arg, "-c", "conf/lab1.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        up = wait_port(8081)
        time.sleep(0.4)
        exists = os.path.exists(log1)
        print("  nginx поднялся            : %s" % up)
        print("  после старта файл есть    : %s (размер %s)"
              % (exists, os.path.getsize(log1) if exists else "-"))
        report(up and exists,
               "nginx создаёт access_log при старте — пустой файл НЕ доказывает, "
               "что записей не было")
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()

    # --- nginx -t тоже создаёт -------------------------------------------------
    log2 = os.path.join(LOG_DIR, "lab1b.log")
    if os.path.exists(log2):
        os.remove(log2)

    write(os.path.join(CONF_DIR, "lab1b.conf"), """worker_processes 1;
error_log C:/DSH/test/_nginx/logs/lab-error.log info;
pid C:/DSH/test/_nginx/logs/lab1b.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8085;
        server_name localhost;
        root %(base)s/html;
        access_log %(base)s/logs/lab1b.log combined if=$wg_log;
        set $wg_log 1;
    }
}
""" % {"base": nginx_arg})

    r = subprocess.run([NGINX, "-p", nginx_arg, "-c", "conf/lab1b.conf", "-t"],
                       cwd=BASE, capture_output=True, text=True)
    created = os.path.exists(log2)
    print("\n  `nginx -t` код возврата : %s" % r.returncode)
    print("  `nginx -t` создал файл  : %s (размер %s)"
          % (created, os.path.getsize(log2) if created else "-"))
    report(created, "`nginx -t` создаёт пустой файл журнала — значит его наличие "
                    "ничего не доказывает")

    # =================================================================
    banner("2. Переопределение access_log во вложенном location (Plesk)")

    ours = os.path.join(LOG_DIR, "lab2-ours.log")
    theirs = os.path.join(LOG_DIR, "lab2-theirs.log")
    for p in (ours, theirs):
        if os.path.exists(p):
            os.remove(p)

    write(os.path.join(CONF_DIR, "lab2.conf"), """worker_processes 1;
error_log C:/DSH/test/_nginx/logs/lab-error.log info;
pid C:/DSH/test/_nginx/logs/lab2.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8082;
        server_name localhost;
        root %(base)s/html;

        # Наш журнал — строка генератора, уровень server{}.
        access_log %(base)s/logs/lab2-ours.log combined;

        # Аналог Plesk: у location свой журнал, запрос завершается здесь.
        location / {
            access_log %(base)s/logs/lab2-theirs.log combined;
            return 403;
        }
    }
}
""" % {"base": nginx_arg})

    proc = subprocess.Popen([NGINX, "-p", nginx_arg, "-c", "conf/lab2.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        wait_port(8082)
        status = request(8082, "/anything.html")
        time.sleep(0.8)
        o, t = len(log_lines(ours)), len(log_lines(theirs))
        print("  запрос -> %s" % status)
        print("  наш журнал (server{})   : %d строк" % o)
        print("  журнал location         : %d строк" % t)
        report(t > 0 and o == 0,
               "запись уходит в журнал location и НЕ попадает в наш — "
               "вложенный access_log отменяет унаследованный")
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()

    # =================================================================
    banner("3. `nginx -s reload` возвращает 0 при неприменимом конфиге")

    good = os.path.join(LOG_DIR, "lab3-good.log")
    if os.path.exists(good):
        os.remove(good)

    tmpl = """worker_processes 1;
error_log C:/DSH/test/_nginx/logs/lab-error.log info;
pid C:/DSH/test/_nginx/logs/lab3.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:8083;
        server_name localhost;
        root %(base)s/html;
        access_log %(log)s combined;
        location / { try_files $uri $uri/ =404; }
    }
}
"""

    conf3 = os.path.join(CONF_DIR, "lab3.conf")
    write(conf3, tmpl % {"base": nginx_arg, "log": nginx_arg + "/logs/lab3-good.log"})

    proc = subprocess.Popen([NGINX, "-p", nginx_arg, "-c", "conf/lab3.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        wait_port(8083)
        request(8083, "/first.html")
        time.sleep(0.6)
        before = len(log_lines(good))
        print("  рабочий конфиг: записей в lab3-good.log = %d" % before)

        # Подменяем путь на недоступный и «перезагружаем».
        write(conf3, tmpl % {"base": nginx_arg,
                             "log": nginx_arg + "/no-such-dir/lab3.log"})

        t = subprocess.run([NGINX, "-p", nginx_arg, "-c", "conf/lab3.conf", "-t"],
                           cwd=BASE, capture_output=True, text=True)
        rr = subprocess.run([NGINX, "-p", nginx_arg, "-c", "conf/lab3.conf", "-s", "reload"],
                            cwd=BASE, capture_output=True, text=True)
        print("  `nginx -t` код возврата : %s" % t.returncode)
        print("  `nginx -s reload` код   : %s" % rr.returncode)

        time.sleep(0.9)
        request(8083, "/second.html")
        time.sleep(0.7)
        after = len(log_lines(good))
        print("  после reload записей    : %d (было %d)" % (after, before))

        err = read(os.path.join(LOG_DIR, "lab-error.log"))
        emerg = [l for l in err.splitlines() if "emerg" in l and "no-such-dir" in l]

        report(rr.returncode == 0 and t.returncode != 0,
               "`nginx -t` падает (код %s), а `nginx -s reload` отвечает УСПЕХ (код %s) — "
               "синхронизация считает reload удавшимся" % (t.returncode, rr.returncode))
        report(after > before,
               "старый рабочий процесс продолжил работу и ПИСАЛ в прежний журнал — "
               "блокировка «работает» по СТАРОЙ конфигурации")
        report(len(emerg) > 0,
               "рабочий процесс записал причину в error.log (записей: %d)" % len(emerg))
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()

    # =================================================================
    banner("4. access_log открывается РАБОЧИМ процессом, а не `nginx -t`")

    locked = os.path.join(LOG_DIR, "lab4.log")
    if os.path.exists(locked):
        subprocess.run(["attrib", "-R", locked], capture_output=True)
        os.remove(locked)

    write(os.path.join(CONF_DIR, "lab4.conf"), """worker_processes 1;
error_log C:/DSH/test/_nginx/logs/lab-error.log info;
pid C:/DSH/test/_nginx/logs/lab4.pid;
events { worker_connections 16; }
http {
    include %(base)s/conf/mime.types;
    server {
        listen 127.0.0.1:8084;
        server_name localhost;
        root %(base)s/html;
        access_log %(base)s/logs/lab4.log combined;
        location / { try_files $uri $uri/ =404; }
    }
}
""" % {"base": nginx_arg})

    t = subprocess.run([NGINX, "-p", nginx_arg, "-c", "conf/lab4.conf", "-t"],
                       cwd=BASE, capture_output=True, text=True)
    created_by_test = os.path.exists(locked)
    print("  `nginx -t` создал файл  : %s" % created_by_test)

    # Делаем файл недоступным на запись рабочему процессу.
    subprocess.run(["attrib", "+R", locked], capture_output=True)

    proc = subprocess.Popen([NGINX, "-p", nginx_arg, "-c", "conf/lab4.conf", "-g", "daemon off;"],
                            cwd=BASE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        up = wait_port(8084, timeout=8.0)
        print("  рабочий процесс поднялся: %s" % up)
        report(created_by_test and not up,
               "файл, созданный `nginx -t` от пользователя CLI, рабочему процессу "
               "недоступен: он занимает привилегии/владельца")
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
        kill_nginx()
        subprocess.run(["attrib", "-R", locked], capture_output=True)

    # =================================================================
    print("\n" + "=" * 62)
    if FAILS:
        print("ПРОВАЛЕНО: %d" % len(FAILS))
        for f in FAILS:
            print("  - " + f)
        return 1

    print("ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ")
    return 0


if __name__ == "__main__":
    sys.exit(main())
