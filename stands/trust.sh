#!/usr/bin/env bash
# HTTPS между стендами (ARCH.md 6): самоподписанные CA через контейнер ssl env-docker,
# сертификат на <name>.test для каждого nginx, взаимное доверие в php/cron обоих стендов.
#   stands/trust.sh b24a b24b
# Запускать после setup.sh обоих стендов (setup.sh сбрасывает confs/nginx к исходнику env-docker).
set -euo pipefail
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}; DOCKER=${DOCKER:-docker}
STANDS=("$@"); [ ${#STANDS[@]} -gt 0 ] || STANDS=(b24a b24b)
BUNDLE=$(mktemp); trap 'rm -f "$BUNDLE"' EXIT

for s in "${STANDS[@]}"; do
    $DOCKER exec -u bitrix "${s}_ssl" bash -c "test -f /ssl/rootCA.cert.pem || ~/cas.sh" >/dev/null
    $DOCKER exec -u bitrix "${s}_ssl" bash -c "test -f /ssl/$s.test.fullchain.cert.pem || ~/srv.sh $s.test" >/dev/null
    sed -i -e "s#^ssl_certificate .*#ssl_certificate /ssl/$s.test.fullchain.cert.pem;#" \
        -e "s#^ssl_certificate_key .*#ssl_certificate_key /ssl/$s.test.key.pem;#" \
        -e "s#^ssl_trusted_certificate .*#ssl_trusted_certificate /ssl/ca-chain.cert.pem;#" \
        "$STANDS_DIR/$s/confs/nginx/ssl/ssl.conf"
done

# системные CA (чтобы не сломать исходящие HTTPS к серверам 1С-Битрикс) + CA обоих стендов
$DOCKER exec "${STANDS[0]}_php" cat /etc/ssl/certs/ca-certificates.crt > "$BUNDLE"
for s in "${STANDS[@]}"; do $DOCKER exec "${s}_ssl" cat /ssl/ca-chain.cert.pem >> "$BUNDLE"; done

for s in "${STANDS[@]}"; do
    $DOCKER exec -i -u bitrix "${s}_ssl" sh -c 'mkdir -p /ssl/trust && cat > /ssl/trust/ca-bundle.pem' < "$BUNDLE"
    printf '; доверие к CA обоих стендов (stands/trust.sh)\nopenssl.cafile=/ssl/trust/ca-bundle.pem\ncurl.cainfo=/ssl/trust/ca-bundle.pem\n' \
        > "$STANDS_DIR/$s/php-local.ini"
    (cd "$STANDS_DIR/$s" && $DOCKER compose restart nginx php cron >/dev/null)
done
echo "HTTPS: ${STANDS[*]/%/.test} — сертификаты выпущены, CA добавлены в php обоих стендов"
