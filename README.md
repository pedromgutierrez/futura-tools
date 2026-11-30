# Odin / Zeus: precificação ultra-segmentada de insumos agrícolas

Plataforma web de precificação para indústrias e distribuidores de insumos agrícolas, operada como serviço em hub. Sucessora do Odin (Sinova, 2025) e do método de Rodrigo Ximenes (desde 2008).

| Pasta | Conteúdo |
|---|---|
| `api/` | Symfony 7 + Doctrine + JWT, mesma stack da XAgro Workflow. Motor de pricing em `api/src/Pricing/Engine` |
| `frontend/` | Vue 3 + Vuetify |
| `docs/` | Especificação de regras |

> **Estado: v0.1 (protótipo).** Esta versão segue a fórmula de desconto da planilha legada (2008).
> A especificação v2 está em revisão e consolida as versões da planilha, da especificação SinAgro (2024) e do Odin (2025),
> com o Odin como modelo de referência. O motor será reescrito depois que a v2 for aprovada.

## Rodar

```bash
cd api && docker compose up -d --build      # API em :8091, cria a empresa demo
cd frontend && npm install && npm run dev   # telas em :5185 (login pricing@zeus.demo / zeus)
```
