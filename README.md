# Futura Tools: precificação da Futura Tintas

Plataforma de precificação e inteligência comercial da **Futura Tintas**. Foi construída sobre o motor do **Zeus/Odin** (`pedromgutierrez/odin`) e adaptada de insumos agrícolas para tintas imobiliárias vendidas a revendas.

| Pasta | Conteúdo |
|---|---|
| `api/` | Symfony 7 + Doctrine + JWT. Motor de pricing em `api/src/Pricing/Engine` (o mesmo do Zeus) |
| `api/tools/futura/` | `build_seed.py`: planilha de vendas → seed da empresa · `build_compras.py`: planilha → histórico por cliente (ficha) · `extract_artifact.py`: artifact → catálogo, política, kits e mapa |
| `frontend/` | Vue 3 + Vuetify |
| `docs/` | `ESPECIFICACAO-FUTURA.md` (o que muda para tintas), `ESPECIFICACAO-V2.md` (motor) e `historico/` |

> **Estado (02/12/2026, v0.2):**
> - **Precificação:** preço de referência e custo reais (artifact "Novos clientes"), índice de preço por perfil do cliente, margem do pedido 25%/30% sobre a receita líquida, massa com desconto livre e kits de entrada.
> - **Carteira:** situação de recompra por cliente.
> - **Mapa de expansão:** municípios, regiões e 170 mil lojas do CNPJ.
> - **Deploy na VPS** pronto (`docs/DEPLOY.md`).
> - **Ainda DEMO:** tetos da matriz por volume, autonomia por papel e juros. Ver `docs/ESPECIFICACAO-FUTURA.md` §5 e §7.

## Rodar

```bash
# opcional: dados reais (ficam fora do git). Sem eles, a subida usa as amostras dos testes.
cd api && python3 tools/futura/build_seed.py ~/Downloads/Vendas_2026.xlsx
python3 tools/futura/build_compras.py ~/Downloads/Vendas_2026.xlsx
python3 tools/futura/extract_artifact.py ~/Downloads/Futura_Tintas___Novos_clientes.html

cd api && docker compose up -d --build      # API em :8095, cria a Futura Tintas
cd frontend && npm install && npm run dev   # telas em :5189
```

Os logins são `pricing@`, `negociador@`, `supervisor@`, `gerente@` e `diretor@futura.demo`, todos com a senha `futura`.

## Testes

```bash
docker compose exec app php bin/phpunit tests/Pricing
```

Os testes do motor do Zeus continuam (paridade com a planilha Odin). Testes da Futura:
- `FuturaTest`: preset, segmentação por volume e venda de ponta a ponta;
- `FuturaPrecoTest`: índice de preço, margem do pedido, massa e carga do artifact;
- `FuturaKitsTest`: kits de entrada.

As amostras de `tests/Pricing/fixtures/` são anonimizadas (base de vendas) ou **sintéticas** (preço, custo e política).

## Produção

`docs/DEPLOY.md` cobre a VPS Hostinger: Docker Compose, Caddy com HTTPS, backup diário e `app:futura:atualizar` para dados novos.

## Trazer correções do motor (Zeus)

```bash
git fetch upstream && git merge upstream/main     # os nomes internos (season, culture) foram mantidos para facilitar
```
