#!/usr/bin/env bash
# Envia os dados da Futura (fora do git: clientes, custos, 170 mil lojas) do SEU computador para a VPS.
# Antes, gere-os localmente:
#   cd api && python3 tools/futura/build_seed.py ~/Downloads/Vendas_2026.xlsx
#          && python3 tools/futura/build_compras.py ~/Downloads/Vendas_2026.xlsx
#          && python3 tools/futura/extract_artifact.py ~/Downloads/Futura_Tintas___Novos_clientes.html
# Uso:  deploy/enviar-dados.sh futura@IP_DA_VPS   [pasta remota, padrão /opt/futura-tools]
set -euo pipefail
cd "$(dirname "$0")/.."
DEST="${1:?informe usuario@ip}"; DIR="${2:-/opt/futura-tools}"
[ -f api/data/futura/seed.json ] && [ -f api/data/futura/catalogo.json ] || { echo "Gere api/data/futura primeiro (ver cabeçalho)."; exit 1; }
rsync -az --delete --stats --chmod=ugo+rX api/data/futura/ "${DEST}:${DIR}/api/data/futura/"
echo "✔ dados enviados. Se a Futura Tintas ainda não existe no banco, rode na VPS: deploy/deploy.sh --sem-pull"
echo "  (o seed só roda quando a empresa não existe; para RECARREGAR preços/carteira, ver docs/DEPLOY.md)"
