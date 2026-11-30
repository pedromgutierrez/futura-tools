# Zeus: especificação do módulo de Pricing (v2)

> **Status:** aprovada por Pedro em 30/11/2026; implementada no código em 30/11/2026 (ver §12). Os pontos marcados **[confirmar]** dependem do Rodrigo e estão na §13.
> Substitui a v0.1 (`historico/ESPECIFICACAO-v0.1.md`), que seguia a planilha legada e misturava conceitos das três versões.

## 0. Bases e ordem de prioridade

| Sigla | Base | Data | Papel nesta especificação |
|---|---|---|---|
| **C** | Odin: documentação Liven (3 PDFs), vídeo de treinamento, telas em produção | 2025 | **Referência principal**: regras, telas e terminologia |
| **B** | Especificação Oferta Estruturada SinAgro (Salesforce CPQ) | fev/2024 | Fórmula de desconto em texto, limites por papel na oferta, chaves da oferta |
| **A** | Planilha `Oferta SinAgro Soja_24_25_infos.xlsm` | 2008 → ~2016 | **Só referência histórica**: AMI, ajuste coletivo, benefício à vista, importação de legado |
| **D** | Reunião com o Rodrigo ("X Agro - Side") | 04/11/2026 | Visão do produto: hub de serviço, CRM, módulos futuros |

Em caso de conflito vale **C**, depois **B**, depois **A**. Se algo de A ou B entrar no Zeus, é como **opção configurável por empresa**, nunca como regra fixa.

## 1. Escopo

**Zeus** é uma plataforma web de **precificação ultra-segmentada para a venda de insumos agrícolas**, operada como **serviço em hub**: uma mesma base atende várias empresas (**indústrias e distribuidores**), cada uma com seus produtos, listas, regras, ofertas e hierarquia.

Princípio: **quanto mais share o cliente dá, maior o ajuste de preço**, combinando:
1. **perfil do cliente** (segmento);
2. **classe do produto** (margem);
3. **ofertas estruturadas** (venda casada por market share).

**Versão 1 (módulo Pricing):**
- configuração por empresa;
- matriz cliente × produto;
- listas de preço e campanhas;
- condições financeiras;
- ofertas estruturadas;
- simulador de negociação (oferta + venda transacional) com autonomia por papel e exceção aprovada;
- margem gerencial;
- histórico com recálculo diário;
- importação de cadastros.

**Fora da v1:** CRM completo (a v1 só consome segmento e área), esteira de pedido (aprovações de produto/socioambiental, assinatura, ordem de venda/ERP), barter, KPIs, regularização ambiental, forecast, NDVI.

## 2. Configuração por empresa

Tudo abaixo vem com um **padrão sugerido** e pode ser renomeado, criado ou removido por empresa.

| Item | Padrão sugerido | Origem |
|---|---|---|
| Segmentos de cliente | C4, C3, C2, C1, VIP, SKAM (faixas de índice 0 / 500 / 1.000 / 2.000 / 3.000) | C |
| Critério de segmento | Índice = Σ área plantada por cultura × peso da cultura (soja = 1,00) | C/D |
| Classes de produto | A (30%), B (20%), C (18%), D (15%), S (12%), F (7%); entre parênteses, a margem de referência | C |
| Hierarquia interna | Consultor → Gerente → Diretor (cadeia de alçada) + Pricing + Admin | B (nomes) + C (papéis de sistema) |
| Canais de venda | Venda direta · Distribuidor · Revenda | A |
| Modo de autonomia (§7) | Cascata | C |
| Benefício à vista (§8) | Desligado | A (opcional) |
| Segmentos de portfólio (agrupamento na tela) | Sementes · Fertilizantes · Defensivos · Especialidades | C |

## 3. Hierarquia de preço

```
Preço de lista (na data-base)                                             ← lista de preços (padrão ou campanha)
 → tempo: juros depois da data-base / antecipação antes (§8)             = preço de lista no vencimento
 → × (1 − ajuste de partida da célula segmento × classe)                 = PREÇO CLIENTE
 → × (1 − desconto de oferta do item, §5)                                = PREÇO OFERTA        (VT: = preço cliente)
 → − autonomia do papel (§7)                                             = PISO DO CONSULTOR
 → − exceção aprovada (ajuste coletivo, §7)                              = PISO COM EXCEÇÃO
Preço negociado: começa no PREÇO DE LISTA; o consultor pode descer até o piso.
```

- O **ajuste total** do rodapé é medido **contra a lista** (Odin).
- Os pisos nunca ficam abaixo do **preço mínimo absoluto** do produto, quando houver.

## 4. Matriz cliente × produto (C)

- Célula = (empresa, safra, segmento, classe [, canal **[confirmar]**]).
- Campos: **ajuste de partida %** (aplicado no preço cliente), **ajuste máximo %** — teto do desconto total sobre a lista (hipótese 2, já implementada; **[confirmar com o Rodrigo, §13]**), **autonomia por papel %** (§7) e, se a empresa usar, **benefício à vista %** (§8).
- Nenhuma linha é editada. Uma nova versão encerra a anterior em D-1. Status: Ativa, Inativa, Programada, Cancelada.

## 5. Oferta estruturada

### 5.1 Estrutura (C + B)
- **Cabeçalho:** nome, cultura, safra, vigência, moeda, lista de preços, regionais, modalidades de pagamento, canais. Ciclo: rascunho (salvamento parcial) → ativa → inativa. Oferta ativa não se edita: copia-se.
- **Restrições da oferta (B):**
  - "sem autonomia adicional" (bloqueia autonomia do papel e exceção nesta oferta);
  - "sem preços visíveis" (o consultor vê só o total);
  - limites de autonomia por papel **próprios da oferta** (vale o menor entre oferta e matriz).
- **Itens:** produto, dose, adoção %, uso % (≈ nº de aplicações), **MS% Oferta** (mínimo obrigatório), **MS% Gatilho**, **MS% Objetivo**, **MS% Máximo**, **desconto máximo do item**, marca de produto locomotiva.
- **Grupos (opcional):** conjunto nomeado de itens (ex.: "Fungicidas"). Substitui as fases da planilha.
- **Combos:** pares `item ← catalisador`. O catalisador é um **item** ou um **grupo** e cada par tem o seu **desconto do combo (%)**.

### 5.2 Volume e share (A = C)
```
área tratada = área da cultura (propriedades selecionadas) × adoção × uso
volume sugerido   = área tratada × dose × MS% objetivo
volume potencial  = área tratada × dose × MS% máximo        (arredondado para cima na embalagem)
volume obrigatório= área tratada × dose × MS% oferta
share real        = volume negociado ÷ (área tratada × dose)
share de um grupo = Σ volume ÷ dose ÷ Σ área tratada dos itens do grupo
```

### 5.3 Fórmula do desconto (B + C, deduzida; **[confirmar com exemplo real]**)
```
progresso(catalisador) = clamp( (share − gatilho) ÷ (objetivo − gatilho), 0, 1 )
contribuição           = desconto do combo × progresso
desconto do item       = min( Σ contribuições, desconto máximo do item )
preço oferta           = preço cliente × (1 − desconto do item)
```
- Abaixo do gatilho o catalisador não contribui. No objetivo contribui inteiro. Acima do objetivo não ganha mais.
- O item **pode ser catalisador de si mesmo** (desconto pelo próprio share).
- **Evidências:**
  - slide 12 do treinamento: Verdavis 6% = 1% (Priori Xtra) + 5% (Biozyme);
  - especificação B: as participações somam;
  - tela do Odin: com objetivo de 50%, os dois pontos observados do Sperto só batem se o gatilho for 10%.
- Catalisador não comprado ou abaixo do gatilho contribui 0. É a decisão 1 do Rodrigo ("nada comprado") traduzida para o modelo aditivo.

## 6. Negociação (C)

- Uma cultura e uma safra por negociação, propriedades do mesmo estado.
- Linhas de **oferta** e de **venda transacional (VT)** na mesma negociação, em contratos separados por tipo (oferta, VT, campanha).
- **Preço negociado começa na lista.** O piso é o do consultor (§3). Na VT, o preço oferta é igual ao preço cliente, e a autonomia vale sobre ele.
- Editar o total redistribui proporcionalmente entre os itens. O novo total não pode ficar abaixo da soma dos pisos.
- **Validações para enviar:**
  - vencimento ≥ hoje;
  - ao menos um item com volume;
  - itens obrigatórios ≥ MS% oferta e ≤ MS% máximo;
  - volume múltiplo da embalagem;
  - preço ≥ piso.
- Recálculo diário às 2h das negociações em aberto (mantém o total negociado; área não muda na safra). Ações: duplicar e marcar como perdida.
- Listas de campanha, com cota de volume (AVEC), selecionáveis na tela. Se a lista ficar indisponível, o salvamento é bloqueado.

## 7. Autonomia e exceção

**Autonomia por papel:** um único mecanismo, que unifica o AMI da planilha (A) e o ajuste adicional por papel do Odin V2 (C).
- O % de cada papel fica na **célula da matriz** e, opcionalmente, **na oferta**. Vale o menor.
- Cada empresa escolhe o modo:
  - **cascata** (C): cada nível soma sobre o anterior. Exemplo: Consultor 2%, Gerente 3% → o Gerente alcança 1 − 0,98 × 0,97 = 4,94%;
  - **teto por papel** (A): cada papel tem o seu limite total. Exemplo: Gerente 5%.

**Exceção aprovada (ajuste coletivo):** substitui a senha diária da planilha.
- O consultor pede um % adicional, com justificativa, para uma negociação.
- Um papel acima decide até o próprio teto de exceção. Reprovação exige motivo.
- Fica tudo registrado.

## 8. Tempo e pagamento

- **Juros** depois da data de início de cobrança e **antecipação** antes dela: meses = dias ÷ 30 × taxa mensal. A taxa de antecipação é configurável e, por padrão, igual à de juros.
- **Benefício à vista** (opcional por empresa):
  - desligado;
  - % fixo por safra;
  - % por segmento × classe (célula da matriz).
  
  É somado à antecipação até a data do pagamento.

## 9. Margem (C + decisões do Rodrigo)

Margem = preço negociado **trazido à data-base** − custo gerencial na data-base. Juros não são margem.
- Visível só para Pricing e Admin.
- Na margem total, fertilizantes ficam de fora, conforme a regra do Odin para a VT. **[confirmar se vale também para linhas de oferta]**

## 10. Papéis de sistema e visibilidade

- **Pricing:** configura matriz, listas, ofertas e condições; vê lista, cliente, custo e margem.
- **Comercial:** papéis da hierarquia; vê a própria carteira e não vê custo nem margem.
- **Aprovador:** decide exceções.
- **Admin.**
- Operador do hub: acessa todas as empresas.

## 11. O que fica de cada versão

| Tema | Fica | Origem | Sai / muda |
|---|---|---|---|
| Taxonomia (segmentos, classes) | Odin, como padrão configurável | C | Pool C1/C2, Mega VIP, Redistribuição viram exemplos de configuração |
| Hierarquia | Configurável; padrão Consultor/Gerente/Diretor | B/C | RTV/GRV/DN viram nomes possíveis |
| Matriz | Ajuste de partida / máximo, versões | C | %Over Price e %Ajuste Inicial Coletivo da planilha saem |
| Estrutura da oferta | Lista + combos + grupos | C + extensão | Grade de 20 fases × 5 posições e "vínculos de volume" manuais saem (o importador de legado converte) |
| Fórmula de desconto | Contribuições somadas entre gatilho e objetivo, teto por item | B + C | Fórmula multiplicativa da planilha sai do produto (fica só no teste de regressão do legado) |
| Preço negociado | Começa na lista; oferta é piso | C | v0.1 começava na oferta |
| Autonomia | Mecanismo único (cascata ou teto) + exceção aprovada | C + A | AMI e ajuste coletivo deixam de ser regras separadas; a senha diária sai |
| Restrições da oferta | Sem autonomia adicional, sem preços visíveis, limites próprios | B | — |
| Tempo | Juros + antecipação | decisões do Rodrigo | — |
| À vista | Benefício opcional | A | — |
| Canal | Dimensão de lista (e matriz, se confirmado) | A | — |
| Margem, VT, validações, recálculo, duplicar | Como no Odin | C | — |

## 12. Mudanças no código (a partir da v0.1)

| # | Item | Situação (30/11/2026) |
|---|---|---|
| 1 | Configuração por empresa (taxonomia, hierarquia, canais, modos) | ✅ `Pricing/Config/CompanySettings`, tela Configuração |
| 2 | Matriz no modelo Odin (partida, máximo, autonomia por papel, à vista, canal opcional) | ✅ entidade, API e tela |
| 3 | Oferta: itens + grupos + combos + restrições | ✅ entidades, validação para ativar, tela |
| 4 | Motor: fórmula §5.3, negociado a partir da lista, autonomia unificada, exceção pela hierarquia | ✅ `Engine/OfferPricing`, `PriceMatrix`, `Autonomy`, `Negotiation` |
| 5 | Legado em `Engine/Legacy` (paridade com a planilha) | ✅ testes de paridade continuam passando |
| 6 | Testes da fórmula | ✅ cenários construídos (sem exemplo real); trocar por um exemplo real do Odin quando houver |
| 7 | Infraestrutura | ⏳ demo v2 pronta; faltam migrations (hoje `schema:update`), testes de API e o importador do legado |

### 12.1 Decisões de implementação (não estavam escritas acima)

- **Volume padrão** de cada item = volume sugerido (MS% objetivo). Volume fora de [MS% oferta, MS% máximo] não é corrigido: vira pendência de envio.
- **Desconto máximo do item = 0** significa "sem teto próprio" (vale a soma dos combos).
- **Gatilho e objetivo de um grupo**, se não informados, são a média dos itens do grupo ponderada pela área tratada.
- **Benefício à vista é somado** à antecipação: lista × (1 + tempo − benefício). À vista, o "vencimento" é a data do pagamento.
- **Baixar o total negociado** divide a redução na proporção da folga de cada item até o seu piso (subir continua proporcional, como no Odin). Motivo: com o negociado começando na lista e pisos diferentes por item, o corte proporcional puro jogava itens com pouco desconto abaixo do próprio piso mesmo com o total válido.
- **Preço negociado por item** pode ser editado (além do total).
- **Exceção**: pedida pelo consultor; decide quem está acima dele na hierarquia, até o teto de exceção do próprio papel (`exceptionCapPct`). Acima do teto, fica para o nível de cima. O teto da matriz continua valendo.
- **Visibilidade**: o comercial vê a lista (é de onde o negociado parte), não vê preço cliente, custo nem margem. Oferta "sem preços visíveis" esconde também os unitários.
- **Usuário sem papel comercial** não tem autonomia (piso = preço oferta).

## 13. Pendências com o Rodrigo

1. **Exemplo real do Odin** (parâmetros de uma oferta + volumes + preços gerados) para confirmar a fórmula (§5.3) e o gatilho.
2. **Uso do "ajuste máximo" da célula.** Implementada a hipótese 2: é o **teto do desconto total** sobre a lista. Preço oferta, piso da autonomia e venda transacional nunca ficam abaixo de lista × (1 − ajuste máximo); o motor trava no teto e sinaliza (`cappedByMatrixMax`). Configurável por empresa (`capTotalDiscountAtMatrixMax`, ligado por padrão); a exceção aprovada (ajuste coletivo) também respeita o teto até o Rodrigo dizer o contrário. Evidência: no vídeo do Odin o Verdavis VIP fica exatamente 10% abaixo da lista. Falta o Rodrigo confirmar.
3. **Canal na matriz:** o canal muda o ajuste da célula ou só a lista de preços?
4. **Fertilizantes fora da margem:** só na VT ou sempre?
