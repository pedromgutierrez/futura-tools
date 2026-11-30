# Odin / Zeus: precificação ultra-segmentada de insumos agrícolas

Plataforma web de precificação para indústrias e distribuidores de insumos agrícolas, operada como serviço em hub. Sucessora do Odin (Sinova, 2025) e do método de Rodrigo Ximenes (desde 2008).

| Pasta | Conteúdo |
|---|---|
| `api/` | Symfony 7 + Doctrine + JWT, mesma stack da XAgro Workflow. Motor de pricing em `api/src/Pricing/Engine` |
| `frontend/` | Vue 3 + Vuetify |
| `docs/` | `ESPECIFICACAO-V2.md` (vigente) e `historico/` |

> **Estado:** o código segue a **especificação v2** (motor Odin: itens + grupos + combos, negociado a partir da lista, autonomia por papel, exceção pela hierarquia). O motor da planilha legada ficou em `api/src/Pricing/Engine/Legacy`, só para paridade.
> A **especificação v2** (`docs/ESPECIFICACAO-V2.md`) foi aprovada e consolida a planilha (2008), a especificação SinAgro (2024)
> e o Odin (2025), com o Odin como referência; a §12 dela traz o que já foi implementado.

## Rodar

```bash
cd api && docker compose up -d --build      # API em :8091, cria a empresa demo
# vindo da v0.1? o schema mudou: recrie o banco de dev com  docker compose down -v
cd frontend && npm install && npm run dev   # telas em :5185 (logins pricing@ · consultor@ · gerente@ · diretor@zeus.demo, senha zeus)
```
