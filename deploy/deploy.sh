#!/usr/bin/env bash
# Atualiza e sobe o Futura Tools na VPS. Rodar em /opt/futura-tools como usuário futura:
#   deploy/deploy.sh            # git pull + build + up
#   deploy/deploy.sh --sem-pull # só rebuild/up (ex.: depois de enviar dados novos)
set -euo pipefail
cd "$(dirname "$0")/.."

[ -f deploy/.env.prod ] || { echo "Falta deploy/.env.prod (copie de deploy/.env.prod.example)"; exit 1; }
[ -f api/data/futura/seed.json ] || echo "⚠ api/data/futura/seed.json não está aqui: rode deploy/enviar-dados.sh do seu computador."

if [ "${1:-}" != "--sem-pull" ]; then
  git pull --ff-only
fi

# Backup antes de mexer (se o banco já existe).
if docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod ps --status running mysql 2>/dev/null | grep -q mysql; then
  deploy/backup.sh || echo "⚠ backup falhou — siga só se souber o que está fazendo"
fi

docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod up -d --build --remove-orphans
docker image prune -f >/dev/null

DOMAIN=$(grep -E '^DOMAIN=' deploy/.env.prod | cut -d= -f2)
echo "▶ aguardando a API…"
for i in $(seq 1 60); do
  if curl -fsS "https://${DOMAIN}/health" >/dev/null 2>&1; then echo "✔ no ar: https://${DOMAIN}"; exit 0; fi
  sleep 5
done
echo "⚠ /health não respondeu em 5 min. Veja: docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod logs --tail=100 api web"
exit 1
