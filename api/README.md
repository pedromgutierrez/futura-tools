# Zeus API (Symfony): precificação ultra-segmentada

Zeus é o sucessor do **Odin** (Sinova/Liven) e do **SIM** (Adama). A planilha de origem nasceu na Bahia em 2008. O app usa a **mesma stack e as mesmas convenções** da plataforma XAgro e da XAgro Workflow: **Symfony 7, Doctrine ORM, lexik JWT, Docker (PHP 8.3/Apache e MySQL 8.4)**. As telas ficam em `zeus-frontend` (Vue 3 com Vuetify).

O modelo é de **prestação de serviço em hub**. Cada empresa atendida (`Company`, por exemplo a Sinova) tem seus produtos, listas de preço, matriz cliente × produto e ofertas, e todas usam o mesmo motor.

Regras e decisões do Rodrigo (04/11/2026): `../docs/ZEUS-PRICING-SPEC.md`.

## Rodar com Docker

```bash
docker compose up -d --build     # 1ª vez: composer install, chaves JWT, schema e empresa demo
curl http://localhost:8091/health
```

A subida cria a **empresa de demonstração** a partir da planilha Odin/SinAgro Soja 24/25: 25 produtos, a matriz completa e a oferta de 20 fases com catalisadores. As datas são deslocadas para hoje. Os logins usam a senha `zeus`:

| Login | Papel | Perfil |
|---|---|---|
| `pricing@zeus.demo` | Pricing: vê lista, cliente, custo e margem; configura matriz e ofertas | DN |
| `rtv@zeus.demo` | Comercial: negocia a própria carteira | RTV/ATV |
| `grv@zeus.demo` | Aprovador: decide ajuste coletivo | GRV |

Para criar outros usuários: `docker compose exec app php bin/console app:create-user email senha ROLE_PRICING --company=sinova-demo --profile=DN`.

## Testes

```bash
docker compose exec app php bin/phpunit tests/Pricing
```

- `ParidadePlanilhaOdinTest`: o motor reproduz a `.xlsm` original célula a célula em 7 cenários.
- `NegociacaoTest`: margem na data-base, redistribuição do total, validações de envio e segmentação.
- `MapeamentoEntidadesTest`: entidades → motor sem perda.
- `DecisoesRodrigoTest`: gatilho de MS%, antecipação, margem na data-base, slot vazio e ajuste por papel em cascata.

## Arquitetura

```
src/Pricing/Engine/      motor PURO (sem Doctrine/Symfony): TimeValue, ClientProductMatrix, OfferEngine, Negotiation, Segmentation
src/Pricing/             serviços: NegotiationCalculator (banco → motor), ClientProductMatrixService (append-only), OfferService
src/Entity/              Company, User, PricingProfile, Product, PriceList(+Item), ClientProductMatrixEntry,
                         FinancialTerm, Offer(+Item), Client(+CropArea), Negotiation, CollectiveAdjustmentRequest
src/Controller/          API JSON /api/* (JWT)
src/Command/             app:zeus:seed-demo · app:create-user · app:negociacoes:recalcular (02:00, worker-recalculo)
```

## API

| Método | Rota | O que faz |
|---|---|---|
| POST | `/api/login_check` | JWT (`{email, password}`) |
| GET | `/api/clients?q=` | Clientes (o comercial vê só a carteira dele) |
| GET | `/api/pricing/manejo/{clientId}` | Configuração de manejo: áreas, ofertas compatíveis, listas, vencimentos |
| POST | `/api/pricing/simulate` | **Simulador**: oferta + VT → linhas, totais, margem, validações |
| GET/POST/PUT | `/api/negotiations[/{id}]` | Histórico e salvamento (o servidor sempre recalcula) |
| POST | `/api/negotiations/{id}/perdida` · `/duplicar` · `/ajuste-coletivo` | Ações do Odin |
| GET · POST | `/api/ajustes` · `/api/ajustes/{id}/decidir` | Alçada do ajuste coletivo (substitui a senha diária) |
| GET/POST | `/api/matrix` · `/api/matrix/{id}/cancelar` | Matriz cliente × produto (append-only) |
| GET/POST/PUT | `/api/offers[/{id}]` · `/ativar` · `/desativar` · `/copiar` | Ofertas estruturadas |
| GET | `/api/products?q=` · `/api/price-lists[/{id}]` | Catálogo |

Um operador do hub (usuário sem empresa, com ROLE_ADMIN) escolhe a empresa pelo header `X-Zeus-Company: <id|slug>`.

## Próximos módulos

1. CRM: área por cultura → índice → segmento automático.
2. Esteira OTC: alçadas Fertilizante/Syngenta/Socioambiental, assinatura, desmembramento em OV.
3. Importador da planilha/ERP: listas, matriz e ofertas.
4. Barter.
5. Gestão de KPIs.
