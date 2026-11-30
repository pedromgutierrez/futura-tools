# Odin / Zeus: precificação ultra-segmentada de insumos agrícolas

Plataforma web de precificação para indústrias e distribuidores de insumos agrícolas, operada como serviço em hub. Sucessora do Odin (Sinova, 2025) e do método de Rodrigo Ximenes (desde 2008).

| Pasta | Conteúdo |
|---|---|
| `api/` | Symfony 7 + Doctrine + JWT, mesma stack da XAgro Workflow. Motor de pricing em `api/src/Pricing/Engine` |
| `frontend/` | Vue 3 + Vuetify |
| `docs/` | `ESPECIFICACAO-V2.md` (vigente) e `historico/` |

> **Estado:** o código é a v0.1 (protótipo, motor no modelo da planilha legada).
> A **especificação v2** (`docs/ESPECIFICACAO-V2.md`) foi aprovada e consolida a planilha (2008), a especificação SinAgro (2024)
> e o Odin (2025), com o Odin como referência. O código será migrado conforme a §12 dela.

## Rodar

```bash
cd api && docker compose up -d --build      # API em :8091, cria a empresa demo
cd frontend && npm install && npm run dev   # telas em :5185 (login pricing@zeus.demo / zeus)
```
