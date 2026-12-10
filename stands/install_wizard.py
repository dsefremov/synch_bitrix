#!/usr/bin/env python3
"""Проходит мастер установки 1С-Битрикс24 по HTTP (без браузера), как это делает форма мастера.
Основа — docker/install-wizard.py из dsefremov/bitrix-shop; добавлен проход мастера решения bitrix:portal.

Шаги: приветствие → лицензионное соглашение → регистрация (пропускается) → проверка системы →
параметры БД → установка модулей (AJAX-шаги, повторяются до __finish) → обновления (__finish) →
создание администратора. Шаг «Выбор решения» не проходится: демо-решение не нужно, сайт s1 уже
создан главным модулем, публичные страницы ставит модуль dsefremov.shop.

Параметры — переменные окружения (значения по умолчанию — только для локального Docker):
HOST_ADDR, HTTP_PORT, DB_HOST, DB_NAME, DB_USER, DB_PASSWORD, BX_ADMIN_LOGIN, BX_ADMIN_PASSWORD, BX_ADMIN_EMAIL, BX_ADMIN_PASSWORD_FILE.
Пароль системного администратора по умолчанию не задан: если BX_ADMIN_PASSWORD пуст, генерируется
случайный и сохраняется в var/bx-admin-password (права 600, каталог var/ не в git); в вывод не печатается.
"""
import html, http.cookiejar, os, re, secrets, sys, urllib.error, urllib.parse, urllib.request

BASE = 'http://' + os.environ.get('HOST_ADDR', '127.0.0.1') + ':' + os.environ.get('HTTP_PORT', '8588')
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def request(data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        return opener.open(BASE + '/', body, timeout=900).read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        sys.exit(f'HTTP {e.code} от мастера: ' + text(e.read().decode('utf-8', 'replace')))


def form_fields(page):
    result = {}
    for match in re.finditer(r'<input[^>]*>', page):
        tag = match.group(0)
        name = re.search(r'name="([^"]*)"', tag)
        value = re.search(r'value="([^"]*)"', tag)
        kind = re.search(r'type="([^"]*)"', tag)
        kind = kind.group(1) if kind else 'text'
        if not name or kind == 'submit' or (kind in ('checkbox', 'radio') and 'checked' not in tag):
            continue
        result[name.group(1)] = html.unescape(value.group(1)) if value else ''
    for m in re.finditer(r'<select[^>]*name="([^"]*)"[^>]*>(.*?)</select>', page, re.S):
        opts = re.findall(r'<option[^>]*value="([^"]*)"([^>]*)>', m.group(2))
        sel = [v for v, attrs in opts if 'selected' in attrs] or [v for v, _ in opts[:1]]
        if sel:
            result[m.group(1)] = html.unescape(sel[0])
    for m in re.finditer(r'<textarea[^>]*name="([^"]*)"[^>]*>(.*?)</textarea>', page, re.S):
        result[m.group(1)] = html.unescape(m.group(2))
    return result


def step_id(page):
    m = re.search(r'name="CurrentStepID" value="([^"]*)"', page)
    return m.group(1) if m else '?'


def text(page):
    page = re.sub(r'<script.*?</script>|<style.*?</style>', '', page, flags=re.S)
    return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', page)))[-1500:]


def next_step(page, extra=None):
    data = form_fields(page)
    data.update(extra or {})
    data['StepNext'] = 'Далее'
    return request(data)


def ajax_steps(page, extra=None):
    """AJAX-шаги мастера: ответ содержит JS с ajaxForm.Post({...}); повторяем, пока не придёт __finish."""
    data = form_fields(page)
    data.update(extra or {})
    for _ in range(1000):
        answer = request(data)
        m = re.search(r'\[response\](.*?)\[/response\]', answer, re.S | re.I)
        if not m:
            sys.exit('Мастер вернул ошибку на AJAX-шаге: ' + text(answer))
        post = re.search(r'ajaxForm\.Post\(\{(.*?)\}', m.group(1), re.S)
        post_args = re.search(r"ajaxForm\.Post\('([^']*)',\s*'([^']*)'", m.group(1))
        if post:
            for key, value in re.findall(r"'(\w+)'\s*:\s*'([^']*)'", post.group(1)):
                data['__wiz_' + key] = value
        elif post_args:  # мастер решения портала: Post(nextStep, nextStepStage, status)
            data['__wiz_nextStep'], data['__wiz_nextStepStage'] = post_args.group(1), post_args.group(2)
        elif 'ajaxForm.StopAjax' in m.group(1) or 'location' in m.group(1):
            print('  AJAX-шаги завершены:', m.group(1)[:200].replace('\n', ' '), flush=True)
            return request(form_fields(page) | {'StepNext': 'Далее'})
        else:
            sys.exit('Неожиданный ответ AJAX-шага: ' + m.group(1)[:1000])
        print('  ', data.get('__wiz_nextStep'), data.get('__wiz_nextStepStage'), flush=True)
        if data.get('__wiz_nextStep') in ('__finish', 'finish'):
            return request(data)
    sys.exit('AJAX-шаги не завершились')


env = os.environ.get


def login(password):
    data = {'AUTH_FORM': 'Y', 'TYPE': 'AUTH', 'USER_LOGIN': env('BX_ADMIN_LOGIN', 'admin'),
            'USER_PASSWORD': password, 'Login': 'Y'}
    body = urllib.parse.urlencode(data).encode()
    opener.open(BASE + '/bitrix/admin/index.php?login=yes', body, timeout=120).read()


def portal_wizard(page):
    """Мастер решения bitrix:portal: жмём «Далее» со значениями по умолчанию, AJAX-шаг установки
    данных повторяем до конца. Демо-данные портала нам не мешают (это пустой портал компании)."""
    for _ in range(40):
        step = step_id(page)
        print('портал: шаг', step, flush=True)
        if step == '?' or 'finish' in step:
            if 'finish' in step:
                next_step(page)
            return
        if step == 'data_install':
            # в сессии остаётся nextStep=main/database от мастера ядра, и форма подставляет его вместо
            # первого сервиса решения: начинаем явно с первого сервиса .services.php портала (search)
            page = ajax_steps(page, {'__wiz_nextStep': 'search', '__wiz_nextStepStage': 'index.php'})
            continue
        page = next_step(page)
    sys.exit('мастер портала не завершился: ' + text(page))


if env('WIZARD_CONTINUE') == '1':
    login(open(env('BX_ADMIN_PASSWORD_FILE')).read().strip())
    portal_wizard(request())
    sys.exit(0)
page = request()
expect = [
    ('welcome', {}),
    ('agreement', {'__wiz_agree_license': 'Y'}),
    ('check_license_key', {'__wiz_lic_key_variant': 'N'}),
    ('requirements', {}),
    ('create_database', {
        '__wiz_host': env('DB_HOST', 'mysql'),
        '__wiz_create_user': 'N', '__wiz_user': env('DB_USER', 'bitrix'),
        '__wiz_password': os.environ['DB_PASSWORD'],
        '__wiz_create_database': 'N', '__wiz_database': env('DB_NAME', 'bitrix'),
        '__wiz_file_access_perms': '0664', '__wiz_folder_access_perms': '0775',
    }),
]
for step, extra in expect:
    if step_id(page) != step:
        sys.exit(f'Ожидался шаг {step}, получен {step_id(page)}: ' + text(page))
    print('шаг', step, flush=True)
    page = next_step(page, extra)

for step in ('create_modules', 'update_modules'):
    if step_id(page) != step:
        sys.exit(f'Ожидался шаг {step}, получен {step_id(page)}: ' + text(page))
    print('шаг', step, flush=True)
    page = ajax_steps(page)

if step_id(page) != 'create_admin':
    sys.exit('Ожидался шаг create_admin, получен ' + step_id(page) + ': ' + text(page))
print('шаг create_admin', flush=True)
password = env('BX_ADMIN_PASSWORD', '')
if not password:
    password = secrets.token_urlsafe(18)
    path = env('BX_ADMIN_PASSWORD_FILE')
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, 'w') as f:
        f.write(password + '\n')
    print('Пароль администратора сохранён в', path, flush=True)
page = next_step(page, {
    '__wiz_login': env('BX_ADMIN_LOGIN', 'admin'), '__wiz_admin_password': password,
    '__wiz_admin_password_confirm': password, '__wiz_email': env('BX_ADMIN_EMAIL', 'admin@b24.test'),
    '__wiz_user_name': 'Системный', '__wiz_user_surname': 'Администратор',
})
portal_wizard(page)
print('Портал установлен.')
