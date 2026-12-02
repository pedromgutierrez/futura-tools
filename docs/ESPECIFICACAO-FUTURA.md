# Futura Tools: especificação v0.1 (precificação da Futura Tintas)

> **Status:** rascunho de 02/12/2026. O Futura Tools é uma cópia do Zeus/Odin (`pedromgutierrez/odin`, remote `upstream`) adaptada para a Futura Tintas.
> O **motor** continua o da especificação v2 do Zeus (`ESPECIFICACAO-V2.md`): hierarquia de preço, matriz, autonomia, exceção, tempo e margem.
> Este documento registra **só o que muda** para tintas. Os itens **[confirmar]** dependem da Futura (§7).

## 1. Contexto

A Futura Tintas é uma indústria de tintas imobiliárias que vende para revendas de tintas e de material de construção.

**Base de vendas jan–ago/2026** (planilha `Vendas_2026.xlsx`):
- 273 mil linhas de pedido, 21 mil pedidos e 7,0 milhões de galões;
- 1.116 clientes compradores, 853 SKUs, 72 negociadores e 628 municípios;
- volume mensal estável, de 0,77 a 1,08 milhão de galões;
- os 20% maiores clientes somam 77% do volume;
- 100 SKUs fazem 80% do volume;
- SP, MG e BA somam 64% do volume.

**O que a base não tem:** preço, desconto, prazo nem custo. Por isso a política comercial atual ainda não é conhecida, e tudo que envolve preço no sistema é DEMO (§5).

**Diferença de fluxo em relação ao agro:** no agro, o negócio são poucas negociações grandes por safra. Na Futura, são cerca de 2.600 pedidos por mês, com mediana de 68 galões. Por isso:
- o valor principal é a **tabela por cliente** (segmento × classe) aplicada a todo pedido;
- o **simulador** fica para pedidos grandes e exceções;
- a integração com a entrada de pedido no ERP é o passo seguinte ao piloto (§8).

## 2. O que muda em relação ao Zeus

| Tema | Zeus (agro) | Futura Tools | Onde está |
|---|---|---|---|
| Segmentação | Σ área plantada × peso da cultura | **Volume de 12 meses em galões** (anualizado quando o histórico é menor) | `segmentationBasis = VOLUME`, `Segmentation::volumeIndex`, `ClientSegmentation`, `Client::volume12m` |
| Segmentos | C4…VIP, SKAM | Bronze (<1 mil gal/ano), Prata (1–5 mil), Ouro (5–15 mil), Diamante (15–40 mil), Platina (≥40 mil) e Key account (manual) **[confirmar]** | `CompanySettings::PRESET_FUTURA` |
| Classes de produto | A…F por margem | Premium, Standard, Econômica, Complemento, Especial (posicionamento da linha) **[confirmar]** | idem; classificação por palavra-chave em `tools/futura/build_seed.py` |
| Portfólio | Sementes, Fertilizantes, Defensivos, Especialidades | Tintas, Complementos, Texturas, Esmaltes, Especialidades | idem; `Product::setPortfolioSegment` aceita o que a empresa configurar |
| Hierarquia | Consultor → Gerente → Diretor | Negociador → Supervisor → Gerente → Diretor **[confirmar]** | idem |
| Canal | Direta, Distribuidor, Revenda | Revenda, Distribuidor, Construtora **[confirmar]** | idem |
| Período | Safra (2026/2027) | **Ano** (`season` = "2026") | `periodLabel = Período` |
| Cultura | Obrigatória por negociação | **Não existe**: `culture = ''`, e a condição financeira é a geral do período | `requireCulture = false`, `NegotiationCalculator`, `OfferService` |
| Produto | Agrupador SAP, volume em L com múltiplo da embalagem | **Linha + embalagem** (`106GL-01` → `106GL`); volume em **embalagens**, com múltiplo 1 | `build_seed.py`, `FuturaCompanyBuilder` |
| Prazo mínimo de entrega | Por segmento do agro | Configurável por portfólio (padrão 1 dia) | `minDeliveryDays` |
| Ofertas estruturadas | Venda casada por share (área × dose) | **Ainda não usadas.** O caminho previsto é a campanha de **mix** (§6) | — |

Os nomes internos do motor (`season`, `culture`, `area`) **foram mantidos**, para continuar fácil trazer correções do `upstream`. Muda o significado, não o nome.

## 3. Taxonomia de produto (hipótese)

Galões por embalagem medidos na base:

| Embalagem | LT | BD | GL | QT |
|---|---|---|---|---|
| Galões | 5 | 4,44 | 1 | 0,25 |

| Classe | Linhas (exemplos) | % do volume |
|---|---|---|
| Premium | Absoluto, Toque | 11% |
| Standard | Super Rendimento STD, Semibrilho Standard | 23% |
| Econômica | Cortex Econ. | 8% |
| Complemento | Massa corrida e acrílica, seladores, fundos, zarcão, aguarrás | 24% |
| Especial | Tinta piso e telha, texturas (Arenato, Rústica, Media Criativa), Futurit (esmaltes), vernizes, resinas | 31% |
| **A confirmar** | Alumiar Semibrilho, Ecológico (base água e epóxi), 4 Estações — entraram como Standard | 4% |

**Hipótese a validar [confirmar]:** cores do mesmo produto (linha + embalagem) têm o mesmo preço de lista. Se houver sobretaxa para cor forte ou base, ela entra como fator na lista.

## 4. Dados e privacidade

- `api/tools/futura/build_seed.py <planilha>` gera `api/data/futura/seed.json`. Esse arquivo fica **fora do git**, porque tem nome de cliente.
- `--amostra N --saida tests/Pricing/fixtures/futura-amostra.json` gera uma amostra **anonimizada** (sem nome, código ERP ou município, e com volumes arredondados). Só ela é versionada, porque é a base dos testes.
- `bin/console app:futura:seed` carrega a base real; `--amostra` carrega a amostra. O `docker-entrypoint.sh` escolhe sozinho.
- **Qualidade da base:**
  - 18,4 mil linhas (690 mil galões) sem nota fiscal: carteira pendente, cancelamento ou ruptura? **[confirmar]**
  - 47 nomes de cliente com mais de um código;
  - 12 códigos com mais de um nome;
  - 1 pedido com data de nota fiscal inválida.

## 5. O que é DEMO (fictício) até a Futura mandar os dados

Fica tudo em `FuturaCompanyBuilder`:

| Item | Valor DEMO |
|---|---|
| Preço de lista por galão | Premium R$ 120, Standard 75, Econômica 45, Complemento 40, Especial 95 |
| Custo gerencial | 65% da lista |
| Ajuste máximo da matriz | Bronze 3–4% … Key 15–24% (por classe); partida = metade do máximo |
| Autonomia (cascata) | Negociador 2%, Supervisor 2%, Gerente 3%, Diretor 5% |
| Teto de exceção | Supervisor 2%, Gerente 4%, Diretor 8% |
| Condição financeira | Lista vale por 28 dias; depois, juros de 1,5% a.m.; sem antecipação; vencimento máximo de 120 dias; à vista com 2% de benefício |

## 6. Próximos módulos (proposta)

1. **Diagnóstico de preço praticado.** Importar as notas fiscais com valor unitário, desconto e prazo. Medir a dispersão de desconto por cliente, SKU e negociador, e a margem que está escapando. É o que justifica (ou não) o resto.
2. **Tabela por cliente.** Exportar o preço por cliente × produto (lista × matriz) para o ERP.
3. **Campanhas de mix.** Usar a oferta estruturada com o "share" trocado por **meta de volume ou de mix**. Exemplo: o desconto na linha premium aumenta conforme a revenda leva complementos.
4. **Expansão territorial.** Cruzar com o "Lugares a Semear": 641 de 5.572 municípios com venda, e galões per capita.

## 7. Pendências com a Futura

1. Tabela de preços vigente (por produto e embalagem) e a política de descontos atual (quem dá quanto).
2. Custo padrão por produto: margem de referência das classes.
3. Validar segmentos, classes, hierarquia e canais (§2), e as 46 linhas sem classe confirmada.
4. Condições de pagamento praticadas: prazos, juros e desconto à vista.
5. Significado das linhas sem nota fiscal; unificação dos clientes com códigos duplicados.
6. Mapa negociador (código) → nome → supervisor, para criar os usuários reais.

## 8. Fora da v0.1

- Integração com o ERP (pedido, nota fiscal e tabela).
- CRM.
- Telas de importação.
- Migrations: o projeto ainda usa `schema:update`, como o Zeus.
