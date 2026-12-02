#!/bin/zsh
# Futura Tools — sobe tudo no Mac com dois cliques (API + banco no Docker, telas com Vite).
# Logs em .local-logs/ (o Claude lê daí). Para parar: feche esta janela e rode parar-local.command.
cd "$(dirname "$0")"
LOG="$PWD/.local-logs"; mkdir -p "$LOG"
exec > >(tee "$LOG/rodar.log") 2>&1
echo "== Futura Tools · $(date) =="

# 1. Docker Desktop
if ! command -v docker >/dev/null 2>&1; then
  echo "✗ Docker não encontrado. Instale o Docker Desktop: https://www.docker.com/products/docker-desktop/"; read -k1 "?Enter para fechar"; exit 1
fi
if ! docker info >/dev/null 2>&1; then
  echo "▶ abrindo o Docker Desktop…"; open -a Docker
  for i in {1..60}; do docker info >/dev/null 2>&1 && break; sleep 3; done
  docker info >/dev/null 2>&1 || { echo "✗ Docker não iniciou em 3 min"; read -k1 "?Enter para fechar"; exit 1; }
fi
echo "✓ Docker ok"

# 2. Dados da Futura
[ -f api/data/futura/seed.json ] && echo "✓ dados da Futura presentes" || echo "⚠ api/data/futura vazio: vai carregar as amostras de teste"

# 2b. Limpeza única: versões antigas deste script subiam no projeto "api" (o mesmo nome do Zeus) e
#     trocavam o app do Zeus pelo da Futura. Remove só os containers que vieram DESTA pasta.
for c in api-app-1 api-worker-recalculo-1 api-mysql-1; do
  wd=$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}' "$c" 2>/dev/null)
  if [ "$wd" = "$PWD/api" ]; then echo "▶ removendo $c (era da Futura no projeto do Zeus)"; docker rm -f "$c" >/dev/null; fi
done

# 3. API + banco
echo "▶ subindo API e banco (1ª vez: alguns minutos)…"
(cd api && docker compose up -d --build --remove-orphans) || { echo "✗ falha no docker compose"; read -k1 "?Enter para fechar"; exit 1; }
echo "▶ aguardando a API em http://localhost:8095/health …"
for i in {1..120}; do curl -fsS http://localhost:8095/health >/dev/null 2>&1 && break; sleep 5; done
(cd api && docker compose logs --no-color --tail=200 app > "$LOG/api.log" 2>&1)
curl -fsS http://localhost:8095/health >/dev/null 2>&1 && echo "✓ API no ar" || { echo "✗ API não respondeu em 10 min (log em .local-logs/api.log)"; read -k1 "?Enter para fechar"; exit 1; }

# Garante tabelas e a Futura (idempotente: se a empresa já existe, o seed não faz nada).
echo "▶ garantindo o banco e a Futura Tintas…"
(cd api && docker compose exec -T app sh -c '[ -f config/jwt/private.pem ] || php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction') > "$LOG/jwt.log" 2>&1 \
  && echo "✓ chaves de login ok" || { echo "✗ falha nas chaves de login (log em .local-logs/jwt.log)"; read -k1 "?Enter para fechar"; exit 1; }
(cd api && docker compose exec -T app php bin/console doctrine:schema:update --force --no-interaction) > "$LOG/schema.log" 2>&1 \
  && echo "✓ tabelas ok" || { echo "✗ falha ao criar as tabelas (log em .local-logs/schema.log)"; read -k1 "?Enter para fechar"; exit 1; }
SEED_ARGS=""; [ -f api/data/futura/seed.json ] || SEED_ARGS="--amostra"
(cd api && docker compose exec -T app php bin/console app:futura:seed $SEED_ARGS --no-interaction) > "$LOG/seed.log" 2>&1 \
  && { echo "✓ Futura Tintas carregada"; tail -3 "$LOG/seed.log"; } || { echo "✗ falha no seed (log em .local-logs/seed.log)"; read -k1 "?Enter para fechar"; exit 1; }

# 4. Telas
if ! command -v npm >/dev/null 2>&1; then
  echo "✗ Node/npm não encontrado. Instale o Node LTS: https://nodejs.org"; read -k1 "?Enter para fechar"; exit 1
fi
cd frontend
echo "▶ instalando dependências do front…"
npm install --no-audit --no-fund || { echo "✗ npm install falhou"; read -k1 "?Enter para fechar"; exit 1; }
( sleep 6; open "http://localhost:5189" ) &
echo "▶ telas em http://localhost:5189 — login pricing@futura.demo / futura (deixe esta janela aberta)"
npm run dev
