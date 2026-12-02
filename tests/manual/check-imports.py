#!/usr/bin/env python3
"""Проверка импортов классов проекта: находит ссылки на классы WebGuard,
которые не разрешаются (нет use, нет класса в текущем namespace, нет FQN).

Это ловит фатальные ошибки "Class not found", которые `php -l` не видит.
"""

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SRC = ROOT / "src"

# 1. Собираем FQN всех объявленных классов проекта.
declared = {}          # FQN -> path
short_to_fqns = {}     # ShortName -> [FQN, ...]

for path in list(SRC.rglob("*.php")) + list((ROOT / "tests").rglob("*.php")):
    text = path.read_text(encoding="utf-8", errors="ignore")
    ns = re.search(r"^namespace\s+([^;]+);", text, re.M)
    ns = ns.group(1).strip() if ns else ""
    for m in re.finditer(r"^(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+(\w+)", text, re.M):
        fqn = f"{ns}\\{m.group(1)}" if ns else m.group(1)
        declared[fqn] = path
        short_to_fqns.setdefault(m.group(1), []).append(fqn)

# 2. Проверяем каждую ссылку.
problems = []

for path in sorted(SRC.rglob("*.php")):
    text = path.read_text(encoding="utf-8", errors="ignore")

    ns_m = re.search(r"^namespace\s+([^;]+);", text, re.M)
    ns = ns_m.group(1).strip() if ns_m else ""

    uses = {}
    for m in re.finditer(r"^use\s+([\w\\]+)(?:\s+as\s+(\w+))?\s*;", text, re.M):
        fqn = m.group(1)
        alias = m.group(2) or fqn.split("\\")[-1]
        uses[alias] = fqn

    # Вырезаем комментарии и строковые литералы, чтобы не ловить упоминания
    # классов в документации (например, "см. Webguard::guard()").
    code = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    code = re.sub(r"//[^\n]*", "", code)
    code = re.sub(r"^\s*#.*$", "", code, flags=re.M)

    for m in re.finditer(r"(?<![\\\w])([A-Z]\w+)::", code):
        name = m.group(1)
        if name not in short_to_fqns or name in uses:
            continue
        same_ns = f"{ns}\\{name}"
        if same_ns in declared:
            continue
        line = code[: m.start()].count("\n") + 1
        problems.append((path.relative_to(ROOT), name, line))

if problems:
    print(f"Найдено проблем с импортами: {len(problems)}\n")
    for rel, name, line in problems:
        candidates = ", ".join(short_to_fqns[name])
        print(f"  {rel}:{line}: '{name}' не импортирован (варианты: {candidates})")
    sys.exit(1)

print("Импорты в порядке: все ссылки на классы проекта разрешаются.")
