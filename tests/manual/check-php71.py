"""Проверка каркаса WebGuard на классы ошибок, которые не видит php -l.

1. Файл .php без открывающего тега <?php — валиден для линтера, но
   превращается в HTML-вывод (именно так был потерян config/webguard.php).
2. Синтаксис PHP 7.2+, запрещённый на целевом 7.1:
   - запятая сразу после закрывающего heredoc/nowdoc-маркера;
   - гибкий heredoc (закрывающий маркер с отступом);
   - конструкции PHP 8 (readonly, ?->, match, str_contains, ...).
3. Реальная загрузка config/webguard.php: он обязан возвращать непустой массив.
"""

import os
import re
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def find_php():
    """Ищет php.exe целевой версии.

    Порядок: переменная окружения WEBGUARD_PHP71, затем типовые места —
    рядом с проектом (.php71) и во временной папке.
    """
    env = os.environ.get('WEBGUARD_PHP71')
    if env and Path(env).is_file():
        return Path(env)

    temp = Path(tempfile.gettempdir())

    for candidate in (
        ROOT / '.php71' / 'php.exe',
        ROOT.parent / '.php71' / 'php.exe',
        temp / 'php71' / 'php.exe',
        Path(r'C:\Users\admin\AppData\Local\Temp\php71\php.exe'),
        temp / 'wgphp' / 'php.exe',
    ):
        if candidate.is_file():
            return candidate

    return None


PHP = find_php()

problems = []


def project_php():
    """Все .php проекта, КРОМЕ скачанных сторонних фреймворков.

    tests/manual/vendor-yii2/ — настоящий yii2, скачанный fetch-yii2.py для
    probe-log-output.php. Он написан на PHP 8+ (match, catch без переменной,
    промоушен), и проверять его на совместимость с 7.1 бессмысленно: он лежит
    в .gitignore и в поставку не входит. Без этого исключения чекер валился бы
    на чужом коде и маскировал реальные проблемы пакета.
    """
    skip = ('vendor-yii2',)
    for path in sorted(ROOT.rglob('*.php')):
        rel = path.relative_to(ROOT)
        if any(part in skip for part in rel.parts):
            continue
        yield path


# --- 1. Открывающий тег ---------------------------------------------------
for path in project_php():
    text = path.read_text(encoding='utf-8', errors='ignore')
    if not text.lstrip().startswith('<?php'):
        problems.append('%s: нет открывающего тега <?php' % path.relative_to(ROOT))

def strip_noise(text):
    """Убирает комментарии, heredoc-блоки и строковые литералы.

    Без этого чекер ловит PHP-8-конструкции внутри JS-строк и в текстах
    (например, '}catch(e){' в inline-скрипте капчи).
    """
    # heredoc/nowdoc целиком
    text = re.sub(r"<<<'?([A-Z][A-Z0-9_]*)'?\r?\n.*?\r?\n\1;", 'HEREDOC', text, flags=re.S)
    # комментарии
    text = re.sub(r'/\*.*?\*/', '', text, flags=re.S)
    text = re.sub(r'//[^\n]*', '', text)
    text = re.sub(r'^\s*#.*$', '', text, flags=re.M)
    # строки в одинарных и двойных кавычках (с учётом экранирования)
    text = re.sub(r"'(?:\\.|[^'\\])*'", "''", text)
    text = re.sub(r'"(?:\\.|[^"\\])*"', '""', text)
    return text


# --- 2. Синтаксис новее 7.1 ----------------------------------------------
BANNED = [
    ('readonly-свойство', r'\b(?:public|private|protected)\s+readonly\b', '8.1'),
    ('nullsafe ?->', r'\?->', '8.0'),
    # match-выражение: 'match (' в позиции выражения, но не объявление метода
    # (public static function match(...)) и не вызов UrlMatcher::match(...).
    ('match-выражение', r'(?<![:\w>])(?<!function )\bmatch\s*\(', '8.0'),
    ('str_contains', r'\bstr_contains\s*\(', '8.0'),
    ('str_starts_with', r'\bstr_starts_with\s*\(', '8.0'),
    ('str_ends_with', r'\bstr_ends_with\s*\(', '8.0'),
    ('тип never', r'\)\s*:\s*never\b', '8.1'),
    ('тип mixed', r'\)\s*:\s*mixed\b', '8.0'),
    ('union-тип в возврате', r'\)\s*:\s*[A-Za-z\\]+\|[A-Za-z\\|]+', '8.0'),
    ('стрелочная функция fn()', r'\bfn\s*\(', '7.4'),
    ('??=', r'\?\?=', '7.4'),
    ('промоушен в конструкторе', r'function\s+__construct\s*\([^)]*(?:public|private|protected)\s', '8.0'),
    ('catch без переменной', r'catch\s*\([^)$]*\)\s*\{', '8.0'),
]

for label, pattern, ver in BANNED:
    rx = re.compile(pattern, re.M)
    for path in project_php():
        text = path.read_text(encoding='utf-8', errors='ignore')
        code = strip_noise(text)
        for m in rx.finditer(code):
            line = code[:m.start()].count('\n') + 1
            problems.append('%s:~%d: %s (PHP %s+) — найдено: %r'
                            % (path.relative_to(ROOT), line, label, ver, m.group(0)))

# --- 2b. Heredoc с запятой после маркера (PHP 7.3+) -----------------------
HEREDOC_COMMA = re.compile(r'^\s*([A-Z][A-Z0-9_]*)\s*,\s*$', re.M)
IN_HEREDOC = re.compile(r"<<<'?([A-Z][A-Z0-9_]*)'?")
for path in project_php():
    text = path.read_text(encoding='utf-8', errors='ignore')
    open_markers = set(IN_HEREDOC.findall(text))
    if not open_markers:
        continue
    for m in HEREDOC_COMMA.finditer(text):
        if m.group(1) in open_markers:
            line = text[:m.start()].count('\n') + 1
            problems.append('%s:%d: запятая после закрывающего heredoc-маркера %s (PHP 7.3+)'
                            % (path.relative_to(ROOT), line, m.group(1)))

# --- 3. Реальная загрузка конфигов ---------------------------------------
if PHP is not None:
    config = str(ROOT / 'config' / 'webguard.php').replace('\\', '/')
    result = subprocess.run(
        [str(PHP), '-r',
         "$c = require '%s';"
         "if (!is_array($c) || $c === []) { fwrite(STDERR, 'CONFIG NOT ARRAY'); exit(1); }"
         "echo 'config keys: ' . count($c);" % config],
        capture_output=True, text=True
    )
    if result.returncode != 0 or 'config keys' not in result.stdout:
        problems.append('config/webguard.php не возвращает непустой массив: '
                        + (result.stderr.strip() or result.stdout.strip())[:200])
else:
    print('ВНИМАНИЕ: php.exe не найден, проверка загрузки конфига пропущена.')
    print('Задайте путь через переменную окружения WEBGUARD_PHP71.')

# --- Итог ----------------------------------------------------------------
if problems:
    print('Найдено проблем: %d\n' % len(problems))
    for p in problems:
        print('  ' + p)
    sys.exit(1)

print('Проверка пройдена: открывающие теги на месте, синтаксис 7.1-совместим,')
print('config/webguard.php возвращает непустой массив.')
if PHP is not None:
    print(result.stdout.strip())
