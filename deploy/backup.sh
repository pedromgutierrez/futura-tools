#!/usr/bin/env bash
# Backup manual do banco (o serviço "backup" já faz um por dia às 03:00). Rodar na VPS.
#   deploy/backup.sh                 → deploy/backups/futura-AAAAMMDD-HHMM.sql.gz
# Restaurar:  gunzip -c deploy/backups/ARQUIVO.sql.gz | docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod exec -T mysql sh -c 'mysql -ufutura -p"$MYSQL_PASSWORD" futura'
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p deploy/backups
f="deploy/backups/futura-$(date +%Y%m%d-%H%M).sql.gz"
docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod exec -T mysql \
  sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump -ufutura --single-transaction --routines futura' | gzip > "$f"
echo "✔ $f ($(du -h "$f" | cut -f1))"
