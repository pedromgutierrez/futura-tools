#!/usr/bin/env bash
# Roda NA VPS (chamado pelo publicar-vps.sh do Mac). Sobe o Futura Tools e liga o subdomínio no
# Caddy central (/opt/mcps), sem tocar nos outros apps:
#   1. cria deploy/.env.vps na 1ª vez (segredos aleatórios; senha do admin vem do Mac por stdin)
#   2. docker compose (projeto futura-tools) — banco, API, telas, recálculo e backup
#   3. acrescenta o bloco do subdomínio ao Caddyfile central, com backup, validação e reload;
#      se a validação falhar, restaura o arquivo original e não recarrega nada
set -euo pipefail
cd "$(dirname "$0")/.."
DOMAIN="${FUTURA_DOMAIN:-futura.pedrogutierrez.cloud}"
CENTRAL_DIR="${CENTRAL_DIR:-/opt/mcps}"
CENTRAL_CADDY="${CENTRAL_CADDY:-caddy}"
ENVF=deploy/.env.vps
COMPOSE=(docker compose -f deploy/docker-compose.vps.yml --env-file "$ENVF")

# leitura para todos no código e nos dados (o Apache do container roda como www-data); segredos ficam de fora
chmod -R a+rX api frontend 2>/dev/null || true

echo "▶ [vps] rede do Caddy central"
NET=$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$CENTRAL_CADDY" | tr ' ' '\n' | grep -m1 'mcps_net$' || true)
[ -n "$NET" ] || { echo "✗ não achei a rede do container $CENTRAL_CADDY"; exit 1; }
echo "  $NET"

if [ ! -f "$ENVF" ]; then
  echo "▶ [vps] 1ª publicação: gerando segredos"
  [ -s deploy/.admin-senha ] || { echo "✗ falta a senha do administrador (deploy/.admin-senha)"; exit 1; }
  ADMIN_EMAIL="${1:?informe o e-mail do administrador}"
  umask 077
  {
    echo "DOMAIN=$DOMAIN"
    echo "CENTRAL_NETWORK=$NET"
    echo "MYSQL_ROOT_PASSWORD=$(openssl rand -hex 24)"
    echo "MYSQL_PASSWORD=$(openssl rand -hex 24)"
    echo "APP_SECRET=$(openssl rand -hex 32)"
    echo "JWT_PASSPHRASE=$(openssl rand -hex 32)"
    echo "FUTURA_SEED=1"
    echo "FUTURA_ADMIN_EMAIL=$ADMIN_EMAIL"
    printf 'FUTURA_ADMIN_PASSWORD=%s\n' "$(cat deploy/.admin-senha)"
  } > "$ENVF"
fi
shred -u deploy/.admin-senha 2>/dev/null || rm -f deploy/.admin-senha
mkdir -p deploy/backups

echo "▶ [vps] build e subida (1ª vez: ~5–10 min)"
"${COMPOSE[@]}" up -d --build --remove-orphans

echo "▶ [vps] aguardando a API"
ok=0
for i in $(seq 1 90); do
  if "${COMPOSE[@]}" exec -T web wget -qO- http://api/health >/dev/null 2>&1; then ok=1; break; fi
  sleep 5
done
[ "$ok" = 1 ] || { echo "✗ API não respondeu"; "${COMPOSE[@]}" logs --tail=80 api; exit 1; }
echo "✓ API no ar"
"${COMPOSE[@]}" logs --tail=40 api | grep -E "Futura Tintas pronta|já existe|seed|✗|ERROR" || true
# O administrador já foi criado no 1º boot: a senha não precisa ficar guardada no servidor.
if grep -q '^FUTURA_ADMIN_PASSWORD=.' "$ENVF" && "${COMPOSE[@]}" logs api 2>/dev/null | grep -qE "Futura Tintas pronta|já existe"; then
  tmp=$(mktemp); grep -v '^FUTURA_ADMIN_PASSWORD=' "$ENVF" > "$tmp"; echo "FUTURA_ADMIN_PASSWORD=" >> "$tmp"; cat "$tmp" > "$ENVF"; rm -f "$tmp"
  echo "✓ senha do administrador removida do .env.vps"
fi

echo "▶ [vps] subdomínio no Caddy central"
CF="$CENTRAL_DIR/Caddyfile"
if grep -q "^$DOMAIN" "$CF"; then
  echo "  bloco já existe em $CF"
else
  BAK="$CF.bak-futura-$(date +%Y%m%d-%H%M%S)"
  cp -p "$CF" "$BAK"
  # append (mesmo inode): o Caddyfile é montado como arquivo no container
  cat >> "$CF" <<BLOCO

# Futura Tools (precificação Futura Tintas) — login próprio do app, sem o SSO Google.
# Projeto Docker: /opt/futura-tools (deploy/docker-compose.vps.yml).
$DOMAIN {
	encode zstd gzip
	header Strict-Transport-Security "max-age=31536000; includeSubDomains"
	reverse_proxy futura-web:80
}
BLOCO
  if docker exec "$CENTRAL_CADDY" caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/tmp/caddy-validate.log 2>&1; then
    docker exec "$CENTRAL_CADDY" caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile
    echo "✓ Caddy central recarregado (backup em $BAK)"
  else
    cat "$BAK" > "$CF"
    echo "✗ Caddyfile inválido com o bloco novo — restaurei o original. Detalhe:"; tail -20 /tmp/caddy-validate.log
    exit 1
  fi
fi

echo "▶ [vps] testando https://$DOMAIN (o certificado pode levar alguns segundos)"
for i in $(seq 1 24); do
  if curl -fsS "https://$DOMAIN/health" >/dev/null 2>&1; then echo "✓ NO AR: https://$DOMAIN"; exit 0; fi
  sleep 5
done
echo "⚠ https://$DOMAIN ainda não respondeu; veja: docker logs --tail=50 $CENTRAL_CADDY"
exit 1
