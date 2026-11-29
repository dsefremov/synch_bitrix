#!/usr/bin/env python3
"""Патчит docker-compose.yml официального bitrix-tools/env-docker под один из двух стендов.

Использование: patch_compose.py <compose.yml> <name> <http_port> <https_port> <subnet> <module_src> [<prototypes_src>]

Что меняется (ARCH.md, раздел 6):
- container_name dev_* -> <name>_* (две копии на одной машине);
- подсеть сети dev -> <subnet>;
- порты nginx -> <http_port>:80, <https_port>:443;
- php 8.4.28 и конфиги php84 (php и cron), Percona Server 8.4.11 вместо 8.0 по умолчанию;
- отключены (profile "disabled"): lego (занимает порт 80 хоста, публичного домена нет), postgres
  (стенды на MySQL), sphinx (поиск для прототипа не нужен, экономия памяти);
- nginx подключён к общей внешней сети b24sync с алиасом <name>.test: так стенды видят друг друга
  по HTTPS без localhost; php/cron тоже в b24sync, чтобы ходить на <peer>.test;
- модуль из репозитория монтируется только для чтения в /opt/www/local/modules/dsefremov.tasksync.
"""
import sys
import yaml

path, name, http_port, https_port, subnet, module_src = sys.argv[1:7]
prototypes_src = sys.argv[7] if len(sys.argv) > 7 else ''
with open(path, encoding='utf-8') as f:
    doc = yaml.safe_load(f)

doc['networks']['dev']['ipam']['config'] = [{'subnet': subnet}]
# предсказуемое имя моста: под него stands/firewall.sh открывает FORWARD
doc['networks']['dev']['driver_opts'] = {'com.docker.network.bridge.name': 'br-' + name}
doc['networks']['b24sync'] = {'external': True, 'name': 'b24sync'}

services = doc['services']
for svc_name, svc in services.items():
    if 'container_name' in svc:
        svc['container_name'] = svc['container_name'].replace('dev_', name + '_', 1)

for svc_name in ('lego', 'postgres', 'sphinx'):
    services[svc_name]['profiles'] = ['disabled']
services['php']['depends_on'] = ['mysql']

services['mysql']['image'] = 'quay.io/bitrix24/percona-server:8.4.11-v1-rhel'
services['mysql']['volumes'].append('./my-local.cnf:/etc/my.cnf.d/zz-local.cnf:ro')

module_mount = module_src + ':/opt/www/local/modules/dsefremov.tasksync:ro'
for svc_name in ('php', 'cron'):
    svc = services[svc_name]
    svc['image'] = 'quay.io/bitrix24/php:8.4.28-fpm-v1-alpine'
    svc['volumes'] = [v.replace('./confs/php82/', './confs/php84/') for v in svc['volumes']]
    svc['volumes'].append(module_mount)
    svc['volumes'].append('./php-local.ini:/usr/local/etc/php/conf.d/zz-local.ini:ro')
    if prototypes_src:  # сценарии прототипов этапа 1 (prototypes/), только чтение
        svc['volumes'].append(prototypes_src + ':/opt/prototypes:ro')
    svc['networks']['b24sync'] = {}
services['cron']['volumes'].append('ssl_data:/ssl/')

nginx = services['nginx']
nginx['ports'] = [f'{http_port}:80', f'{https_port}:443']
nginx['volumes'].append(module_mount)
nginx['networks']['b24sync'] = {'aliases': [name + '.test']}

with open(path, 'w', encoding='utf-8') as f:
    yaml.safe_dump(doc, f, allow_unicode=True, sort_keys=False, width=200)
print(f'{path}: patched for {name} ({http_port}/{https_port}, {subnet})')
