#!/bin/zsh
# Publica o Futura Tools em https://futura.pedrogutierrez.cloud (VPS Hostinger). Dois cliques.
cd "$(dirname "$0")"
mkdir -p .local-logs
bash deploy/publicar-vps.sh 2>&1 | tee .local-logs/vps.log
echo; read -k1 "?Enter para fechar"
