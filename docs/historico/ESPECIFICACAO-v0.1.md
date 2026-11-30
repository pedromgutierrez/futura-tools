# Zeus: especificação do módulo de Pricing (v0.1)

> Sucessor do **Odin** (Sinova/Liven, 2024–25) e do **SIM** (Adama). A planilha original nasceu na Bahia em 2008.
> Fontes lidas: `01 Regras Metodologia de Pricing` (37 p.), `02 Esteira OTC / Migração CRM` (22 p.),
> `03 Exceção contratos não assinados` (9 p.), `Especificação Conceitual Oferta SinAgro v1`,
> `Oferta SinAgro Soja_24_25_infos.xlsm` (39 abas, fórmulas e VBA) e o vídeo de treinamento (24/02/2025, 3h45).

## 1. Ideia central

O cliente que dá mais share recebe mais ajuste de preço. O ajuste é segmentado em dois eixos:

| Eixo | Origem | Efeito |
|---|---|---|
| **Perfil do cliente** (VIP, C1…C4, Pool, Mega VIP) | CRM: Σ área × peso da cultura | Define o ajuste inicial e o ajuste máximo |
| **Classe do produto** (A 30% mg … S 12%, F 7%) | Margem do produto | Produto de margem alta permite ajuste maior; fertilizante (F), ajuste zero |
| **Oferta / mix (venda casada)** | Market share por item e catalisadores | O desconto de oferta sobe ou desce conforme o MS% real vs objetivo do próprio item e dos itens catalisadores |

## 2. Hierarquia de preço (por item)

```
Preço de lista (data-base / carência)
  └─ × (1 + juros simples até o vencimento)          → Preço lista no vencimento   [R]
       └─ à vista: × (1 − %cash)                         (juros = 0)
  └─ × (1 − %AjMáx × %AjInicial)                     → Preço cliente              [T]
  └─ piso do perfil: × (1 − %AjMáx × %share do perfil) → Preço mínimo             [S]
  └─ ajuste individual (≤ AMI do perfil) ou coletivo (≤ teto, aprovado)
       → Preço calculado = max(ajustado, mínimo)                                  [AB]
  └─ × (1 − desconto de oferta), nunca abaixo do piso absoluto → Preço oferta    [FW]
  └─ consultor negocia ≥ preço oferta                → Preço negociado
```
As letras entre colchetes são as colunas da aba **Oferta** da planilha.

### 2.1 Tempo: juros e antecipação
`fator = (vencimento − início_cobrança + offset_cultura) / 30 × taxa`. Depois do início de cobrança é **juros** (taxa mensal). Antes é **antecipação** (sinal negativo, taxa de antecipação). A margem é sempre medida na data-base (ver §7, decisões 3 e 4).

### 2.2 Matriz cliente × produto
Chave = `segmento + classe`. Campos: %Ajuste Máx, %Ajuste Inicial Individual (share do máx), %Ajuste Máx Coletivo, %Over Price Coletivo, %Ajuste Inicial Coletivo, AMI por grupo (Distribuidor / RTV / GRV / DN) e %Cash.
Os registros são **append-only**: nunca se editam; um registro novo encerra a vigência do anterior em D-1. Status possíveis: Ativa, Inativa, Programada, Cancelada.

## 3. Oferta estruturada (CRD)

Cabeçalho: cultura, safra, vigência, moeda, regionais[], modalidades de pagamento[], status (rascunho → ativa).
A oferta tem **até 20 fases** (ex.: Fertilizantes, Sementes, TS, Vegetativo, 1ª–3ª Reprodutivo, Dessecação). Cada fase tem:
- 5 posições **catalisadoras** (C1–C5), que influenciam o desconto de outros itens;
- 7 posições extras (P), que só recebem desconto;
- uma linha de **total da fase**, que também pode ser catalisadora.

Parâmetros por item: %adoção, %uso (≈ nº de aplicações), dose, MS% mín / objetivo / máx, fator isolado, fatores de catalisadores (por slot) e fatores de total de fase.

### 3.1 Volume e market share
```
área tratada potencial = área da cultura × %adoção × %uso
vol. mínimo / sugerido / potencial = área tratada × dose × MS% (oferta / obj / máx)
vol. final = clamp(pedido, mín, potencial) arredondado PARA CIMA no múltiplo da embalagem
MS% real = (vol. final / dose) / área tratada × 100
desvio item  = 100 × (MS% real / MS% obj − 1)        (−100 = nada comprado; 0 = no objetivo)
desvio fase  = MS% real fase − MS% obj ponderado     (pontos percentuais)
```

### 3.2 Desconto de oferta
```
índice = desvio_próprio × fator_isolado + Σ fator_slot × desvio_slot + Σ fator_total_fase × desvio_fase
desconto = clamp(%Oferta Marca × (1 + índice/100), %mín, %máx)
preço oferta = max(preço calculado × (1 − desconto), piso absoluto)
```
Um slot **vazio**, mas parametrizado, continua contando como catalisador, com desvio de −100 (decisão 1). Um catalisador abaixo do **MS% gatilho** também conta como −100 (decisão 2).
```
piso do papel = preço oferta × Π(1 − %adicional) para RTV → GRV → DN até o papel do usuário   (decisão 6)
```

### 3.3 Vínculos de volume (venda casada manual)
A planilha tem fórmulas editadas à mão, que o Zeus modela como `volumeLinks`:
- `F3P#1.mín = vol. final de F3C5`
- `F6P#2.sugerido = sugerido de F6P#1`
- `F9C2 (MAXIM XL).máx = MS%(F8C1 REGLONE) × área(F8C1) × dose(MAXIM) × 1,5`

## 4. Negociação (Odin)

- Uma cultura e uma safra por negociação; só propriedades do mesmo estado.
- Tipos de linha: **Oferta** (volume limitado e preço travado no preço oferta) e **VT** (venda transacional: sem limite de volume, preço ≥ preço cliente, preço oferta = preço cliente). Oferta e VT podem ser combinadas e geram contratos separados.
- Ao editar o total negociado, o sistema redistribui proporcionalmente: `novo unit = (total_item / total) × novo_total / volume`. O novo total precisa ser ≥ total da oferta.
- **Margem** = preço negociado trazido à data-base − custo gerencial; margem % = margem / preço DB. Fertilizantes ficam fora da margem.
- Validações para enviar: vencimento ≥ hoje; ao menos um item com volume; volume ≥ MS% oferta e ≤ MS% máx; múltiplo da embalagem; preço ≥ piso (item e total).
- Recalcular diariamente (às 2h) as negociações "em negociação", mantendo o total negociado.
- Campanhas e listas de preço (padrão, campanha, AVEC com cota de volume): uma lista por vez; se a lista ficar indisponível, o preço é zerado e o salvamento bloqueado.
- Previsão de entrega mínima: Fertilizantes D+20, Sementes D+15, Defensivos e Especialidades D+1.
- Status: Em negociação · Oferta inválida · Validação trader · Em aprovação (Fertilizante, Syngenta CNPJ, Syngenta município, Socioambiental) · Em assinatura · Cancelado · Calendarização · Concluído.
- OV por tipo: ZVNO (oferta), ZVNB (VT), ZAVC (AVEC), ZVVO (fertilizantes), ZRBO (bonificação).

## 5. O que NÃO entra no Zeus (substituído)

- **Senha diária** (`dia × valor fixo + código + símbolo`, VBA `calculaSenha`) para liberar ajuste coletivo de GRV/DN: entra no lugar uma **alçada de aprovação** com trilha de auditoria (quem, quando, %).
- Proteção de abas por senha, macros de navegação e impressão.

## 6. Status da implementação (`src/Pricing/Engine`)

| Módulo | Arquivo | Teste |
|---|---|---|
| Juros, à vista, data-base | `TimeValue.php` | paridade com a planilha |
| Matriz cliente × produto, preço cliente/mínimo, AMI, coletivo | `ClientProductMatrix.php` | paridade com a planilha |
| Oferta: volumes, MS%, catalisadores, totais de fase, desconto, vínculos | `OfferEngine.php` | `ParidadePlanilhaOdinTest` (7 cenários, >1.000 campos cada) |
| Negociação: linhas oferta/VT, margem, redistribuição, validações | `Negotiation.php` | `NegociacaoTest` |
| Segmentação por índice (CRM) | `Segmentation.php` | `NegociacaoTest` |
| Entidades → motor (seed/banco) | `Entity/*::toEngine()` | `MapeamentoEntidadesTest` |

Os **cenários de paridade** foram gerados recalculando a `.xlsm` original no LibreOffice com entradas alteradas (`tools/odin-parity/`): base · volumes abaixo do objetivo · catalisadores cruzados (inclusive slot vazio e total de fase) · individual C3/RTV com AMI · a prazo com juros (10,6%) · à vista VIP · coletivo aprovado (3%).

## 7. Decisões de regra (Rodrigo, 04/11/2026)

| # | Pergunta | Decisão | Como ficou no motor |
|---|---|---|---|
| 1 | Slot parametrizado sem produto conta como "nada comprado"? | **Sim** | Desvio −100 como catalisador (igual à planilha) |
| 2 | MS% mínimo vira gatilho de desconto? | **Sim** | `msMinPct` = **gatilho**: um catalisador só contribui a partir dele; abaixo, conta como nada comprado (−100), para que mais share nunca renda menos desconto. O piso de volume virou um campo próprio, **MS% Oferta** (`msOfferPct`), que é como o Odin chama. Na importação da planilha, o "MS% Mínimo" dela vai para `msOfferPct` |
| 3 | Margem: soma nominal (102) ou desconta juros (101,77)? | **Desconta os juros** | Juros a partir do início de cobrança **não são margem**: o preço negociado é trazido à data-base antes de subtrair o custo |
| 4 | Pagar antes do vencimento dá desconto? | **Sim, e o nome é Antecipação** | O preço é função do tempo nos dois sentidos. Antes do início de cobrança: `−meses × taxa de antecipação` (padrão = taxa de juros; `monthlyAnticipationPct` opcional). `applyAnticipation = false` reproduz a planilha legada |
| 5 | Embalagem diferente para C3? | **Cancelada** | Não existe no motor; a embalagem é única por produto |
| 6 | Ajuste adicional por papel (V2 do Odin)? | **Sim** | `roleAdditionalAdjustmentPct` na matriz (+% RTV/GRV/DN/Distribuidor). Em cascata sobre o preço oferta (RTV → GRV → DN até o papel do usuário) forma o **piso do papel**. O total negociado pode descer até esse piso |

Testes: `tests/Pricing/DecisoesRodrigoTest.php`, um teste por decisão. Os 7 cenários de paridade com a planilha continuam passando, porque a planilha da Soja 24/25 não usa gatilho, antecipação nem ajuste por papel.
