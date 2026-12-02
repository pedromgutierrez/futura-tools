#!/bin/zsh
# Para a API e o banco do Futura Tools (os dados do banco ficam guardados para a próxima vez).
cd "$(dirname "$0")/api" && docker compose stop
echo "✓ parado"; read -k1 "?Enter para fechar"
