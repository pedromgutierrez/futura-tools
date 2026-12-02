#!/usr/bin/env bash
# 1ª vez na VPS (Ubuntu 22.04/24.04 da Hostinger), como root:
#   curl -fsSL https://raw.githubusercontent.com/... | bash   ← NÃO: o repositório é privado.
#   Copie este arquivo para a VPS (scp) e rode:  bash bootstrap-vps.sh
# Instala Docker, liga o firewall (22/80/443), cria swap de 2 GB e o usuário "futura".
set -euo pipefail

if ! command -v docker >/dev/null 2>&1; then
  echo "▶ instalando Docker…"
  apt-get update -y
  apt-get install -y ca-certificates curl git ufw
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
  chmod a+r /etc/apt/keyrings/docker.asc
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" > /etc/apt/sources.list.d/docker.list
  apt-get update -y
  apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi

echo "▶ firewall: SSH, HTTP e HTTPS"
ufw allow OpenSSH >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443 >/dev/null
ufw --force enable

if ! swapon --show | grep -q /swapfile; then
  echo "▶ swap de 2 GB (o build do front e do PHP precisam de memória em VPS pequena)"
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

if ! id futura >/dev/null 2>&1; then
  echo "▶ usuário futura (grupo docker)"
  adduser --disabled-password --gecos "" futura
  usermod -aG docker futura
  mkdir -p /home/futura/.ssh && cp -n /root/.ssh/authorized_keys /home/futura/.ssh/ 2>/dev/null || true
  chown -R futura:futura /home/futura/.ssh
fi
mkdir -p /opt/futura-tools && chown futura:futura /opt/futura-tools

cat <<'MSG'

✔ VPS pronta. Próximos passos (como usuário futura):
  1. Chave de deploy: ssh-keygen -t ed25519 -f ~/.ssh/futura_deploy -N ""  e cadastre a .pub em
     GitHub → futura-tools → Settings → Deploy keys (somente leitura).
  2. git clone git@github.com:pedromgutierrez/futura-tools.git /opt/futura-tools
     (com GIT_SSH_COMMAND="ssh -i ~/.ssh/futura_deploy")
  3. cp deploy/.env.prod.example deploy/.env.prod  e preencha (openssl rand -hex 32 para os segredos)
  4. Do seu computador: deploy/enviar-dados.sh futura@IP
  5. Na VPS: deploy/deploy.sh
MSG
