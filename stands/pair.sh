#!/usr/bin/env bash
# stands/pair.sh b24a b24b [key_id] — связать два стенда для dsefremov.tasksync:
# общий ключ HMAC (генерируется один раз, хранится ВНЕ репозитория в $STANDS_DIR/pair/<key_id>.secret, 0600),
# /bitrix/.settings_extra.php на каждом стенде (узел, пир, URL https://<peer>.test, ключи, IP пира в сети b24sync).
# Секрет на экран не выводится. Повторный запуск с новым key_id добавляет ключ (ротация: старые остаются
# принимаемыми); SIGN_KEY=<id> — каким ключом подписывать (по умолчанию key_id); удалить ключ: PAIR_DROP=<id>.
# Ротация без простоя: 1) SIGN_KEY=k1 pair.sh a b k2  2) pair.sh a b k2  3) PAIR_DROP=k1 pair.sh a b k2
# Проверка ADR-013: PRIMARY_OVERRIDE_FOR=b24b PRIMARY_OVERRIDE=b24b pair.sh … — на одном стенде другой primary_node.
set -euo pipefail
A=${1:?}; B=${2:?}; KEY_ID=${3:-k1}; SIGN_KEY=${SIGN_KEY:-$KEY_ID}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}; DOCKER=${DOCKER:-docker}
DIR="$STANDS_DIR/pair"; mkdir -p "$DIR"; chmod 700 "$DIR"
[ -f "$DIR/$KEY_ID.secret" ] || (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$DIR/$KEY_ID.secret")
[ -n "${PAIR_DROP:-}" ] && rm -f "$DIR/$PAIR_DROP.secret"

ips() { # IP контейнеров php и cron стенда в сети b24sync
    for c in "$1_php" "$1_cron"; do
        $DOCKER inspect -f '{{with index .NetworkSettings.Networks "b24sync"}}{{.IPAddress}}{{end}}' "$c"
    done
}
write() { # write <self> <peer>
    local self=$1 peer=$2 keys="" allowed=""
    for f in "$DIR"/*.secret; do
        # только ключи HMAC в формате pair.sh (64 hex); прочие *.secret в каталоге (лицензия Битрикс и т.п.) не трогаем
        grep -qxE '[0-9a-f]{64}' "$f" || continue
        keys+="                '$(basename "$f" .secret)' => '$(cat "$f")',"$'\n'
    done
    for ip in $(ips "$peer"); do allowed+="'$ip/32', "; done
    $DOCKER exec -i -u bitrix "${self}_php" sh -c 'umask 027; cat > /opt/www/bitrix/.settings_extra.php' <<PHP
<?php
// Создано stands/pair.sh — настройки пары стендов dsefremov.tasksync (в git не попадает)
return [
    'dsefremov.tasksync' => [
        'value' => [
            'node_id' => '$self',
            'peer_node_id' => '$peer',
            'primary_node' => '$(if [ "$self" = "${PRIMARY_OVERRIDE_FOR:-}" ]; then echo "$PRIMARY_OVERRIDE"; else echo "$A"; fi)',
            'peer_url' => 'https://$peer.test',
            'sign_key_id' => '$SIGN_KEY',
            'keys' => [
$keys            ],
            'allowed_ips' => [$allowed],
            'require_https' => true,
            'verify_peer_tls' => true,
        ],
        'readonly' => true,
    ],
];
PHP
    echo "$self: .settings_extra.php записан (пир $peer, ключи: $(for f in "$DIR"/*.secret; do grep -qxE '[0-9a-f]{64}' "$f" && basename "$f" .secret; done | tr '\n' ' '), подпись: $SIGN_KEY, IP пира: $allowed)"
}
write "$A" "$B"
write "$B" "$A"
