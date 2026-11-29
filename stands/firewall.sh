#!/usr/bin/env bash
# На некоторых хостах (в т.ч. на box, где работает команда) в legacy-iptables стоит FORWARD DROP,
# и трафик между контейнерами в пользовательских bridge-сетях режется. Открываем FORWARD только
# для мостов стендов (br-b24a, br-b24b, br-b24sync). Идемпотентно; снять: stands/firewall.sh --remove
set -euo pipefail
IPT=${IPT:-iptables-legacy}
command -v "$IPT" >/dev/null || { echo "$IPT не найден, правила не нужны"; exit 0; }
op=-I; [ "${1:-}" = "--remove" ] && op=-D
for dir in -i -o; do
    if [ "$op" = -I ]; then
        $IPT -C DOCKER-USER $dir br-b24+ -j ACCEPT 2>/dev/null || $IPT -I DOCKER-USER $dir br-b24+ -j ACCEPT
    else
        $IPT -D DOCKER-USER $dir br-b24+ -j ACCEPT 2>/dev/null || true
    fi
done
$IPT -S DOCKER-USER
