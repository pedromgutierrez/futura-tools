#!/usr/bin/env bash
# Roda no SEU Mac: envia código e dados (api/data/futura, fora do git) para a VPS e publica.
#   deploy/publicar-vps.sh            (ou dois cliques em publicar-vps.command)
# Usa o SSH que o Mac já tem com a VPS. Outro destino: FUTURA_VPS=usuario@host deploy/publicar-vps.sh
set -euo pipefail
cd "$(dirname "$0")/.."
HOST="${FUTURA_VPS:-root@2.24.125.208}"
DIR=/opt/futura-tools

echo "▶ testando o SSH em $HOST"
ssh -o BatchMode=yes -o ConnectTimeout=10 -o StrictHostKeyChecking=accept-new "$HOST" true \
  || { echo "✗ sem SSH em $HOST. Rode no Terminal: ssh $HOST  (aceite a chave/entre) e tente de novo."; exit 1; }
echo "✓ SSH ok"

[ -f api/data/futura/seed.json ] && [ -f api/data/futura/catalogo.json ] \
  || { echo "✗ faltam os dados em api/data/futura (descompacte o futura-dados.zip)"; exit 1; }

ssh "$HOST" "mkdir -p $DIR"
PRIMEIRA=0
ssh "$HOST" "test -f $DIR/deploy/.env.vps" || PRIMEIRA=1

echo "▶ enviando código e dados"
rsync -az --delete --stats --chmod=ugo+rX \
  --exclude .git --exclude node_modules --exclude frontend/dist --exclude api/vendor --exclude api/var \
  --exclude .local-logs --exclude _to_delete --exclude api/config/jwt --exclude .DS_Store \
  --exclude api/.env.dev --exclude api/.env.test --exclude api/.env.local \
  --exclude deploy/.env.vps --exclude deploy/.env.prod --exclude deploy/backups --exclude deploy/.admin-senha \
  ./ "$HOST:$DIR/"

ADMIN_EMAIL=""
if [ "$PRIMEIRA" = 1 ]; then
  echo
  echo "1ª publicação: crie o login de administrador (perfil pricing) do site."
  read -r -p "  E-mail [pedro.gutierrez2004@gmail.com]: " ADMIN_EMAIL
  ADMIN_EMAIL="${ADMIN_EMAIL:-pedro.gutierrez2004@gmail.com}"
  while :; do
    read -r -s -p "  Senha (mín. 10 caracteres): " P1; echo
    read -r -s -p "  Repita a senha: " P2; echo
    [ "${#P1}" -ge 10 ] && [ "$P1" = "$P2" ] && break
    echo "  senhas diferentes ou curtas — de novo"
  done
  printf '%s' "$P1" | ssh "$HOST" "umask 077; cat > $DIR/deploy/.admin-senha"
  unset P1 P2
fi

echo "▶ publicando na VPS"
ssh "$HOST" "chmod +x $DIR/deploy/*.sh && bash $DIR/deploy/vps-remoto.sh '$ADMIN_EMAIL'"
