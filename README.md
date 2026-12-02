# Futura Tools: precificação da Futura Tintas

Plataforma de precificação e inteligência comercial da **Futura Tintas**. Foi construída sobre o motor do **Zeus/Odin** (`pedromgutierrez/odin`) e adaptada de insumos agrícolas para tintas imobiliárias vendidas a revendas.

| Pasta | Conteúdo |
|---|---|
| `api/` | Symfony 7 + Doctrine + JWT. Motor de pricing em `api/src/Pricing/Engine` (o mesmo do Zeus) |
| `api/tools/futura/` | `build_seed.py`: transforma a planilha de vendas no seed da empresa |
| `frontend/` | Vue 3 + Vuetify |
| `docs/` | `ESPECIFICACAO-FUTURA.md` (o que muda para tintas), `ESPECIFICACAO-V2.md` (motor) e `historico/` |

> **Estado (02/12/2026):**
> - Segmentação por volume, taxonomia de tintas, negociação sem cultura e seed a partir da base de vendas jan–ago/2026.
> - **Preços, custos e matriz ainda são DEMO.** A base de vendas não traz preço (ver `docs/ESPECIFICACAO-FUTURA.md` §5 e §7).

## Rodar

```bash
# opcional: base real (fica fora do git). Sem ela, a subida usa a amostra anonimizada.
cd api && python3 tools/futura/build_seed.py ~/Downloads/Vendas_2026.xlsx

cd api && docker compose up -d --build      # API em :8095, cria a Futura Tintas
cd frontend && npm install && npm run dev   # telas em :5189
```

Os logins são `pricing@`, `negociador@`, `supervisor@`, `gerente@` e `diretor@futura.demo`, todos com a senha `futura`.

## Testes

```bash
docker compose exec app php bin/phpunit tests/Pricing
```

Os testes do motor do Zeus continuam (paridade com a planilha Odin). `FuturaTest` cobre:
- o preset da Futura;
- a segmentação por volume;
- a venda transacional de ponta a ponta com a amostra anonimizada.

## Trazer correções do motor (Zeus)

```bash
git fetch upstream && git merge upstream/main     # os nomes internos (season, culture) foram mantidos para facilitar
```
