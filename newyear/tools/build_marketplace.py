#!/usr/bin/env python3
"""
Сборка пакетов efremoz.newyear для партнёрской системы обновлений 1С-Битрикс.Маркет.

  python3 newyear/tools/build_marketplace.py [--ref HEAD] [--base REF] [--out DIR] [--full-update]

Источник — дерево git на коммите --ref (по умолчанию HEAD), каталог newyear/local/modules/efremoz.newyear:
в пакеты попадают только закоммиченные файлы модуля (без тестов, README, node_modules и прочего).

Результат в --out (по умолчанию /workspace/out-share/marketplace):
  .last_version.zip   полная сборка для первой установки: внутри папка .last_version/ с файлами модуля
                      (install/index.php, install/version.php, include.php, ...), см. урок «Структура полной сборки»
  last_version.zip    тот же архив без точки в имени (для Mac и для файловых менеджеров, скрывающих dot-файлы)
  <версия>.zip        обновление: папка <версия>/ c install/version.php, description.ru, updater.php,
                      version_control.txt и файлами, изменёнными с версии --base (assets/ кладётся всегда:
                      апдейтер копирует их в /local/js, а апдейтер запускается до копирования файлов обновления)
  SHA256SUMS, MANIFEST.txt

Проверки (сборка падает с ошибкой): PARTNER_NAME и PARTNER_URI заданы, версия не 0, есть обязательные файлы,
UTF-8 без BOM и с LF, только допустимые теги в description.ru, php -l для всех .php, нет lang/en без пары и т. д.
"""
import argparse
import hashlib
import io
import os
import re
import subprocess
import sys
import tarfile
import zipfile

MODULE = 'efremoz.newyear'
MODULE_PATH = 'newyear/local/modules/efremoz.newyear'
MARKET_PATH = 'newyear/market/updates'
ALLOWED_TAGS = {'b', 'i', 'u', 'li', 'ul', 'span', 'br'}
REQUIRED = ['install/index.php', 'install/version.php', 'include.php']
# исключаем из пакетов всё, что не относится к работе модуля
EXCLUDE_RE = re.compile(r'(^|/)(\.git[^/]*|node_modules|tests?|vendor|\.DS_Store|Thumbs\.db|[^/]*\.(md|log|bak|orig|swp|map))(/|$)', re.I)


def git(*args, cwd, binary=False):
    out = subprocess.run(['git', *args], cwd=cwd, check=True, stdout=subprocess.PIPE).stdout
    return out if binary else out.decode('utf-8')


def read_tree(repo, ref, path):
    """{относительный путь: байты} для всех файлов каталога path на коммите ref."""
    data = git('archive', '--format=tar', f'{ref}:{path}', cwd=repo, binary=True)
    files = {}
    with tarfile.open(fileobj=io.BytesIO(data)) as tf:
        for m in tf.getmembers():
            if m.isfile():
                files[m.name] = tf.extractfile(m).read()
    return files


def fail(msg):
    print('ОШИБКА СБОРКИ: ' + msg, file=sys.stderr)
    sys.exit(1)


def check_text(name, data):
    if data.startswith(b'\xef\xbb\xbf'):
        fail(f'{name}: BOM')
    if b'\r' in data:
        fail(f'{name}: CRLF/CR (нужен LF)')
    try:
        data.decode('utf-8')
    except UnicodeDecodeError:
        fail(f'{name}: не UTF-8')


def php_lint(name, data):
    r = subprocess.run(['php', '-l'], input=data, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    if r.returncode != 0:
        fail(f'php -l {name}: ' + r.stdout.decode('utf-8', 'replace'))


def version_of(files):
    m = re.search(rb'"VERSION"\s*=>\s*"([0-9]+\.[0-9]+\.[0-9]+)"', files['install/version.php'])
    if not m or m.group(1) in (b'0', b'0.0.0'):
        fail('install/version.php: не найдена версия вида "X.Y.Z" в двойных кавычках или она равна нулю')
    return m.group(1).decode()


def validate_module(files):
    for r in REQUIRED:
        if r not in files:
            fail(f'нет обязательного файла {r}')
    idx = files['install/index.php'].decode()
    if not re.search(r"""\$this->PARTNER_NAME\s*=\s*['"][^'"]+['"]""", idx):
        fail('install/index.php: PARTNER_NAME не задан')
    if not re.search(r"""\$this->PARTNER_URI\s*=\s*['"]https?://[^'"]+['"]""", idx):
        fail('install/index.php: PARTNER_URI не задан (Маркет отвергнет архив: «Неверное содержимое архива с обновлением»)')
    if 'class efremoz_newyear extends CModule' not in idx:
        fail('install/index.php: класс установщика должен называться efremoz_newyear')
    for name, data in files.items():
        if name.endswith(('.php', '.js', '.css', '.ru', '.txt')):
            check_text(name, data)
        if name.endswith('.php'):
            php_lint(name, data)
    ru = {n for n in files if n.startswith(('lang/ru/', 'install/lang/ru/'))}
    for n in ru:
        if n.replace('/ru/', '/en/', 1) not in files:
            fail(f'нет английской пары для {n}')


def validate_description(text):
    for t in re.findall(r'</?\s*([a-zA-Z0-9]+)[^>]*>', text):
        if t.lower() not in ALLOWED_TAGS:
            fail(f'description.ru: недопустимый тег <{t}> (разрешены {", ".join(sorted(ALLOWED_TAGS))})')


def write_zip(path, entries, mtime):
    """entries: [(имя в архиве, байты)]; детерминированно: фиксированное время, права 644, порядок по имени."""
    with zipfile.ZipFile(path, 'w', zipfile.ZIP_DEFLATED) as z:
        for name, data in sorted(entries):
            zi = zipfile.ZipInfo(name, date_time=mtime)
            zi.compress_type = zipfile.ZIP_DEFLATED
            zi.external_attr = 0o644 << 16
            z.writestr(zi, data)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--ref', default='HEAD')
    ap.add_argument('--base', default=None, help='коммит предыдущей версии: в обновление войдут только изменённые с него файлы')
    ap.add_argument('--full-update', action='store_true', help='в обновление положить все файлы модуля')
    ap.add_argument('--out', default='/workspace/out-share/marketplace')
    args = ap.parse_args()

    repo = git('rev-parse', '--show-toplevel', cwd=os.path.dirname(os.path.abspath(__file__))).strip()
    sha = git('rev-parse', args.ref, cwd=repo).strip()
    ts = int(git('show', '-s', '--format=%ct', sha, cwd=repo).strip())
    import time
    t = time.gmtime(ts)
    mtime = (t.tm_year, t.tm_mon, t.tm_mday, t.tm_hour, t.tm_min, t.tm_sec)

    files = {n: d for n, d in read_tree(repo, sha, MODULE_PATH).items() if not EXCLUDE_RE.search(n)}
    validate_module(files)
    version = version_of(files)

    os.makedirs(args.out, exist_ok=True)
    manifest = [f'efremoz.newyear {version}', f'commit {sha}', f'built from git tree (no working copy files)']

    # --- полная сборка
    full = [(f'.last_version/{n}', d) for n, d in files.items()]
    full_path = os.path.join(args.out, '.last_version.zip')
    write_zip(full_path, full, mtime)
    write_zip(os.path.join(args.out, 'last_version.zip'), full, mtime)
    manifest.append(f'.last_version.zip: {len(full)} файлов')

    # --- обновление
    upd_src = f'{MARKET_PATH}/{version}'
    try:
        upd_files = read_tree(repo, sha, upd_src)
    except subprocess.CalledProcessError:
        fail(f'нет каталога {upd_src} с description.ru и version_control.txt для версии {version}')
    if 'description.ru' not in upd_files:
        fail(f'{upd_src}/description.ru обязателен')
    desc = upd_files['description.ru']
    check_text('description.ru', desc)
    validate_description(desc.decode())
    if 'version_control.txt' in upd_files:
        check_text('version_control.txt', upd_files['version_control.txt'])
        for line in upd_files['version_control.txt'].decode().split('\n'):
            if line.strip() and not re.fullmatch(r'[a-z0-9_.]+,\d+(\.\d+){1,3}', line.strip()):
                fail(f'version_control.txt: строка «{line}» не вида модуль,версия')

    if args.full_update or not args.base:
        changed = set(files)
    else:
        base_files = {n: d for n, d in read_tree(repo, args.base, MODULE_PATH).items() if not EXCLUDE_RE.search(n)}
        changed = {n for n, d in files.items() if base_files.get(n) != d}
    # assets нужны апдейтеру в любом случае; install/updater.php уходит в корень как updater.php
    changed |= {n for n in files if n.startswith('assets/')}
    changed.discard('install/updater.php')
    changed.add('install/version.php')
    if 'install/updater.php' not in files:
        fail('нет install/updater.php')

    upd = [(f'{version}/{n}', files[n]) for n in sorted(changed)]
    upd.append((f'{version}/updater.php', files['install/updater.php']))
    upd.append((f'{version}/description.ru', desc))
    if 'version_control.txt' in upd_files:
        upd.append((f'{version}/version_control.txt', upd_files['version_control.txt']))
    upd_path = os.path.join(args.out, f'{version}.zip')
    write_zip(upd_path, upd, mtime)
    manifest.append(f'{version}.zip: {len(upd)} файлов; база: {args.base or "нет (все файлы)"}')
    manifest += ['', '.last_version.zip:'] + [f'  {n}' for n, _ in sorted(full)]
    manifest += ['', f'{version}.zip:'] + [f'  {n}' for n, _ in sorted(upd)]

    sums = []
    for fn in ['.last_version.zip', 'last_version.zip', f'{version}.zip']:
        with open(os.path.join(args.out, fn), 'rb') as f:
            sums.append(f'{hashlib.sha256(f.read()).hexdigest()}  {fn}')
    with open(os.path.join(args.out, 'SHA256SUMS'), 'w') as f:
        f.write('\n'.join(sums) + '\n')
    with open(os.path.join(args.out, 'MANIFEST.txt'), 'w') as f:
        f.write('\n'.join(manifest) + '\n')
    print('\n'.join(manifest[:4]))
    print('\n'.join(sums))


if __name__ == '__main__':
    main()
