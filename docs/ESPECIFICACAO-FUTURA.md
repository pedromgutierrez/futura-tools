# Futura Tools: especificação v0.3 (precificação e expansão da Futura Tintas)

> **Status:** v0.3 de 02/12/2026 (§9.1: campanhas por meta, ficha do cliente e menu em grupos). A v0.2 incorpora o artifact "Futura Tintas — Novos clientes" (§9): preço de referência e custo reais, margem do pedido, kits de entrada, carteira com recompra e mapa de expansão. O Futura Tools é uma cópia do Zeus/Odin (`pedromgutierrez/odin`, remote `upstream`) adaptada para a Futura Tintas.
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

**O que a base não tem:** preço, desconto, prazo nem custo. O preço de referência e o custo vêm do artifact (§9). O que continua DEMO está em §5.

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

## 5. O que é DEMO (fictício) até a Futura confirmar

Fica tudo em `FuturaCompanyBuilder`. Com o artifact carregado, preço e custo deixam de ser DEMO.

| Item | Valor DEMO |
|---|---|
| Preço de lista e custo | Só **sem** o artifact: Premium R$ 120/galão, Standard 75, Econômica 45, Complemento 40, Especial 95; custo = 65% da lista |
| Ajuste máximo da matriz por segmento de volume | Bronze 3–4% … Key 15–24% (por classe). Com o artifact, a partida é 0%, porque o índice de porte já é o "preço normal" |
| Autonomia (cascata) | Negociador 2%, Supervisor 2%, Gerente 3%, Diretor 5% |
| Teto de exceção | Supervisor 2%, Gerente 4%, Diretor 8% |
| Condição financeira | Lista vale por 28 dias; depois, juros de 1,5% a.m.; sem antecipação; vencimento máximo de 120 dias; à vista com 2% de benefício |

## 6. Próximos módulos (proposta)

1. **Diagnóstico de preço praticado.** Importar as notas fiscais com valor unitário, desconto e prazo. Medir a dispersão de desconto por cliente, SKU e negociador, e a margem que está escapando. É o que justifica (ou não) o resto.
2. **Tabela por cliente.** Exportar o preço por cliente × produto (lista × matriz) para o ERP.
3. **Campanhas de mix.** Usar a oferta estruturada com o "share" trocado por **meta de volume ou de mix**. Exemplo: o desconto na linha premium aumenta conforme a revenda leva complementos.
4. **Expansão territorial.** Cruzar com o "Lugares a Semear": 641 de 5.572 municípios com venda, e galões per capita.

## 7. Pendências com a Futura

1. Confirmar se o "preço de referência" do artifact é a tabela oficial ou o preço médio praticado, e o que entra no custo (frete? comissão?). Enviar a tabela oficial, se for outra coisa, e a política de descontos atual (quem dá quanto).
2. O extrato que alimentou o artifact (vendas jan–out **com valor**) e, se houver, o script que gerou o artifact.
3. Validar segmentos, classes, hierarquia e canais (§2), e as 46 linhas sem classe confirmada.
4. Condições de pagamento praticadas: prazos, juros e desconto à vista.
5. Significado das linhas sem nota fiscal; unificação dos clientes com códigos duplicados.
6. Mapa negociador (código) → nome → supervisor, para criar os usuários reais.

## 9. O que veio do artifact "Novos clientes" (v0.2)

`api/tools/futura/extract_artifact.py <html>` gera, em `data/futura/` (fora do git):

| Arquivo | Conteúdo | Uso |
|---|---|---|
| `catalogo.json` | 199 produtos: preço de referência **sem ICMS**, custo, linha, litros | Lista "Referência <ano>" e custo gerencial. 198 batem com os produtos da base |
| `politica.json` | PIS/COFINS 9,25%, fator de ICMS por UF, margem do pedido 25% (mínima) e 30% (ideal), índice de preço por tipo de loja × porte × região, massa com desconto livre até 50% | `CompanySettings` (`netRevenueTaxPct`, `icmsFactorByUf`, `orderMargin`, `priceIndex`, `freeDiscountProducts`) |
| `kits.json` | 30 kits de entrada (tipo × porte × região), com 5 opções cada | `EntryKits` e o botão "Kit de entrada" na negociação |
| `carteira.json` | 1.059 clientes com situação de recompra; 819 ligados a uma loja do CNPJ (tipo e porte) | `Client.purchaseStatus`, `storeType`, `porte`, `cityCode`; tela Carteira |
| `mercado/painel.json`, `mercado/lojas/<IBGE>.json`, `mercado/redes.json` | Mercado por UF, região imediata e município; 170 mil lojas do CNPJ; redes por raiz do CNPJ | Tela Mapa |

**Regras de preço (motor):**
- **Preço do perfil.** Lista × índice (tipo de loja, porte, região), em `PriceMatrix::prices` via `listPriceFactor`. Sem perfil, vale o preço de referência, sinalizado na tela.
- **Margem de contribuição sobre a receita líquida.** Preço na data-base × (1 − PIS/COFINS) − custo (`Negotiation::lineMargin`).
- **Margem do PEDIDO** (`OrderMargin`):
  - sinal OK (≥ 30%), LIMITE (≥ 25%) ou ABAIXO;
  - a folga de desconto que ainda cabe;
  - quando está abaixo, sugere quanto somar de cada produto para voltar à margem;
  - o desconto máximo da massa, em degraus de 5%.

  Pedido ABAIXO gera pendência de envio (`MARGEM_PEDIDO_ABAIXO`), a menos que haja exceção aprovada.
- **Massa (302BL):** desconto livre até 50%. O piso da linha não é a autonomia do papel; quem segura o resultado é a margem do pedido.
- **ICMS:** o motor trabalha sem ICMS; a tela mostra o total com o fator da UF do cliente.
- **Visibilidade:** o comercial vê o sinal, a folga e o desconto possível da massa, mas não vê margem em % nem custo.

**Telas novas:**
- **Carteira:** situação de recompra, volume, perfil, Negociar e Kit.
- **Mapa:** Brasil por UF colorido pelo share frente à meta de 4,1%; municípios com venda e alvos; ficha da cidade com clientes, lojas do CNPJ, rede e "cadastrar e negociar o kit"; aba Cidades com a lista de oportunidades.

**Operação:**
- `app:futura:atualizar [--simular]` aplica dados novos (preço, política, carteira) sem apagar negociações.
- Deploy em `docs/DEPLOY.md`.

## 9.1 v0.3: sem resquício de safra, ficha do cliente e menu em grupos

**Vocabulário de tintas** (`frontend/src/vocab.js`, a partir de `requireCulture` e `periodLabel`):
- Ofertas viram **Campanhas por meta de volume**: o item tem *Meta (emb.)* e *Mínimo / Gatilho / Objetivo / Máximo % da meta*. Padrões de um item novo: meta 10, gatilho 50%, objetivo 100%, máximo 200%. Sem cultura, sem adoção/uso (área = 1).
- Nova campanha nasce com o período e a lista de preço mais recentes, vigência de 3 meses e pagamento a prazo e à vista (antes falhava: safra e cultura eram obrigatórias). Regiões vazias = todas.
- "Safra" vira "Período" em Matriz, Histórico, Início, Exceções e Configuração; pesos de cultura somem.
- A Configuração ganhou o card **Política de preço e margem**: margem mínima e ideal do pedido, PIS/COFINS, produtos com desconto livre (massa), índice de preço por perfil de loja e fator de ICMS (só exibição).

**Ficha do cliente** (`Clientes › Ficha`, `GET /api/futura/clientes/{id}/ficha`): o comercial só vê a própria carteira.
- *Resumo:* volume 12 meses, pedidos, ticket, intervalo entre pedidos e última compra. Recompra = dias desde a última compra ÷ intervalo médio: até 1× em dia, até 1,5× hora de ligar, acima disso atrasado. Também mostra a tendência (3 últimos meses contra os 3 anteriores, ±15%), o volume por mês e o mix por linha.
- *Compras:* os 15 produtos com mais volume.
- *Oportunidades:* produtos que pelo menos 40% das revendas da mesma faixa de volume (quintil) compram e o cliente não.
- *Negociações:* as do sistema, com status da margem.
- *Contato:* cadastro e a loja do CNPJ no mapa (endereço, telefone, e-mail, capital, rede).
- A recompra é medida no **fim da base** de vendas, não na data de hoje. Dados: `tools/futura/build_compras.py` → `data/futura/compras.json` (fora do git).

**Menu:** Início · Clientes (Carteira | Mapa | Ficha) · Vendas (Negociar | Histórico | Exceções) · Preços (Campanhas | Matriz | Configuração). As sub-abas ficam abaixo do cabeçalho, e o botão do grupo volta à última sub-aba usada.

## 10. Fora da v0.3

- Integração com o ERP (pedido, nota fiscal e tabela).
- CRM.
- Telas de importação.
- Migrations: o projeto ainda usa `schema:update`, como o Zeus.
