<?php

namespace App\Pricing\Engine;

/**
 * Camada de NEGOCIAÇÃO (Odin — "Negociação de oferta", "Venda transacional", "Margem e custo").
 *
 * Uma linha é OFERTA (volume entre o MS% oferta e o MS% máximo) ou VT — venda transacional: sem
 * limite de volume, e preço oferta = preço cliente.
 *
 * Spec v2 §6: o PREÇO NEGOCIADO COMEÇA NA LISTA (no vencimento). O consultor desce até o PISO dele:
 * preço oferta (VT: preço cliente) menos a autonomia do papel e a exceção aprovada (§7). O ajuste
 * total do rodapé é medido contra a lista.
 *
 * @phpstan-type Line array{kind: string, code?: string|null, productId: string, productName: string,
 *   portfolioSegment?: string|null, packageMultiple: float, volume: float, volumeMin?: float|null, volumeMax?: float|null,
 *   listPrice: float, clientPrice: float, offerPrice: float, negotiatedPrice: float, managementCost?: float|null}
 */
final class Negotiation
{
    public const OFERTA = 'OFERTA';
    public const VT = 'VT';

    /** Previsão mínima de entrega por segmento (Odin — Resumo/Calendarização). */
    public const MIN_DELIVERY_DAYS = [
        'FERTILIZANTES' => 20,
        'SEMENTES' => 15,
        'DEFENSIVOS' => 1,
        'ESPECIALIDADES' => 1,
    ];

    /**
     * Linhas negociáveis a partir do resultado da oferta (só itens com produto e volume).
     * `negotiatedByCode` = preço negociado informado pelo consultor por item (senão, a lista).
     *
     * @param array<string, mixed> $result resultado de OfferPricing::price()
     * @param list<array<string, mixed>> $products
     * @param array<string, float> $negotiatedByCode
     * @return list<array<string, mixed>>
     */
    public static function linesFromOffer(array $result, array $products, array $negotiatedByCode = []): array
    {
        $byId = [];
        foreach ($products as $p) {
            $byId[(string) $p['productId']] ??= $p;
        }
        $lines = [];
        foreach ($result['items'] as $i) {
            if (empty($i['productId']) || $i['volumeFinal'] <= 0) {
                continue;
            }
            $p = $byId[$i['productId']];
            $lines[] = [
                'kind' => self::OFERTA,
                'code' => $i['code'],
                'productId' => $i['productId'],
                'productName' => $i['productName'],
                'portfolioSegment' => $p['portfolioSegment'] ?? null,
                'packageMultiple' => (float) $p['packageMultiple'],
                'volume' => $i['volumeFinal'],
                'volumeMin' => $i['volumeMin'],
                'volumeMax' => $i['volumePotential'],
                'listPrice' => $i['listPriceAtDue'],
                'clientPrice' => $i['clientPrice'],
                'offerPrice' => $i['offerPrice'],
                'floorPrice' => $i['floorPrice'],
                'floorLimitedBy' => $i['floorLimitedBy'],
                'negotiatedPrice' => isset($negotiatedByCode[$i['code']]) ? (float) $negotiatedByCode[$i['code']] : $i['listPriceAtDue'],
                'managementCost' => $p['managementCost'] ?? null,
            ];
        }
        return $lines;
    }

    /**
     * Linha de venda transacional: preço oferta = preço cliente; piso = preço cliente − autonomia.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $ctx contexto do motor (OfferPricing)
     * @return array<string, mixed>
     */
    public static function transactionalLine(array $product, float $volume, PriceMatrix $matrix, array $ctx): array
    {
        $cell = $matrix->get($ctx['segment'], $product['productClass'], $ctx['channel'] ?? null);
        $pr = PriceMatrix::prices($product, $cell, $ctx, TimeValue::fractionUntil($ctx['financial'], $ctx['dueDate']));
        $client = max($pr['clientPrice'], $pr['productFloorPrice']);
        $fl = Autonomy::floor($client, $cell, $ctx, null, $pr['capPrice'], $pr['productFloorPrice']);
        // Desconto livre (massa na Futura): o piso é a lista menos o desconto livre máximo; quem segura
        // o resultado é a margem do PEDIDO (OrderMargin), não a autonomia do papel.
        if (isset($product['freeDiscountMaxPct'])) {
            $fl = ['floorPrice' => $pr['listPriceAtDue'] * (1 - (float) $product['freeDiscountMaxPct'] / 100), 'floorLimitedBy' => 'DESCONTO_LIVRE'];
        }
        return [
            'kind' => self::VT,
            'code' => null,
            'productId' => (string) $product['productId'],
            'productName' => $product['name'],
            'portfolioSegment' => $product['portfolioSegment'] ?? null,
            'packageMultiple' => (float) $product['packageMultiple'],
            'volume' => $volume,
            'listPrice' => $pr['listPriceAtDue'],
            'clientPrice' => $client,
            'offerPrice' => $client,
            'floorPrice' => $fl['floorPrice'],
            'floorLimitedBy' => $fl['floorLimitedBy'],
            'negotiatedPrice' => $pr['listPriceAtDue'],
            'managementCost' => $product['managementCost'] ?? null,
            'freeDiscountMaxPct' => $product['freeDiscountMaxPct'] ?? null,
        ];
    }

    /**
     * Piso negociável da linha: preço oferta (oferta) ou preço cliente (VT), menos a autonomia do
     * papel e a exceção aprovada.
     *
     * @param array<string, mixed> $l
     */
    public static function floorOf(array $l): float
    {
        return (float) ($l['floorPrice'] ?? ($l['kind'] === self::OFERTA ? $l['offerPrice'] : $l['clientPrice']));
    }

    /**
     * Margem gerencial = preço negociado trazido à data-base − custo gerencial (Odin).
     *
     * @param array<string, mixed> $line
     * `$netTaxPct`: imposto sobre a receita (PIS/COFINS na Futura). A margem passa a ser sobre a
     * RECEITA LÍQUIDA: preço na data-base × (1 − imposto) − custo. Com 0, é a regra do Odin.
     *
     * @return array{priceAtBase: float, netRevenue: float, marginValue: float, marginPct: float}|null
     */
    public static function lineMargin(array $line, float $interestFactor, float $netTaxPct = 0.0): ?array
    {
        if (!isset($line['managementCost'])) {
            return null;
        }
        $pb = TimeValue::priceAtBase((float) $line['negotiatedPrice'], $interestFactor - 1);
        $net = $pb * (1 - $netTaxPct / 100);
        $mv = $net - (float) $line['managementCost'];
        return ['priceAtBase' => $pb, 'netRevenue' => $net, 'marginValue' => $mv, 'marginPct' => $net == 0.0 ? 0.0 : (100 * $mv) / $net];
    }

    /**
     * Rodapé da tela de negociação. Fertilizantes ficam fora da margem total.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, float>
     */
    public static function totals(array $lines, float $interestFactor, float $netTaxPct = 0.0): array
    {
        $t = ['list' => 0.0, 'client' => 0.0, 'offer' => 0.0, 'floor' => 0.0, 'negotiated' => 0.0, 'marginValue' => 0.0, 'marginBase' => 0.0];
        foreach ($lines as $l) {
            $v = (float) $l['volume'];
            $t['list'] += $l['listPrice'] * $v;
            $t['client'] += $l['clientPrice'] * $v;
            $t['offer'] += $l['offerPrice'] * $v;
            $t['floor'] += self::floorOf($l) * $v;
            $t['negotiated'] += $l['negotiatedPrice'] * $v;
            $m = self::lineMargin($l, $interestFactor, $netTaxPct);
            if ($m && ($l['portfolioSegment'] ?? null) !== 'FERTILIZANTES') {
                $t['marginValue'] += $m['marginValue'] * $v;
                $t['marginBase'] += $m['netRevenue'] * $v;
            }
        }
        return [
            'list' => $t['list'],
            'client' => $t['client'],
            'offer' => $t['offer'],
            'floor' => $t['floor'],
            'negotiated' => $t['negotiated'],
            'marginValue' => $t['marginValue'],
            'marginPct' => $t['marginBase'] == 0.0 ? 0.0 : (100 * $t['marginValue']) / $t['marginBase'],
            // Ajuste total contra a LISTA (Odin): negativo = desconto concedido.
            'adjustmentValue' => $t['negotiated'] - $t['list'],
            'adjustmentPct' => $t['list'] == 0.0 ? 0.0 : (100 * ($t['negotiated'] - $t['list'])) / $t['list'],
        ];
    }

    /**
     * Edição do preço negociado total (Odin, regra 10). Não aceita total abaixo da soma dos pisos.
     *
     * - SUBIR o total: redistribui proporcionalmente ao valor de cada item (regra do Odin).
     * - BAIXAR o total: a redução é dividida na proporção da FOLGA de cada item até o seu piso.
     *   Como o negociado começa na lista (spec v2 §6) e os pisos diferem por item, o corte
     *   puramente proporcional jogaria itens com pouco desconto abaixo do próprio piso mesmo com
     *   o total válido. Assim, qualquer total ≥ Σ pisos é atingível sem violar nenhum item.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public static function redistributeNegotiatedTotal(array $lines, float $newTotal): array
    {
        $current = 0.0;
        $floor = 0.0;
        $room = 0.0;
        foreach ($lines as $l) {
            $current += $l['negotiatedPrice'] * $l['volume'];
            $floor += self::floorOf($l) * $l['volume'];
            $room += max(0.0, $l['negotiatedPrice'] - self::floorOf($l)) * $l['volume'];
        }
        if ($newTotal < $floor - 1e-6) {
            throw new PricingException(sprintf('Total negociado %.2f abaixo do piso permitido ao seu papel (%.2f)', $newTotal, $floor));
        }
        if ($current == 0.0) {
            return $lines;
        }
        $cut = $current - $newTotal;
        if ($cut > 0 && $room > $cut - 1e-6) {
            return array_map(static function (array $l) use ($cut, $room) {
                if ($l['volume'] == 0) {
                    return $l;
                }
                $r = max(0.0, $l['negotiatedPrice'] - self::floorOf($l)) * $l['volume'];
                $l['negotiatedPrice'] = ($l['negotiatedPrice'] * $l['volume'] - $cut * $r / $room) / $l['volume'];
                return $l;
            }, $lines);
        }
        return array_map(static function (array $l) use ($current, $newTotal) {
            if ($l['volume'] == 0) {
                return $l;
            }
            $l['negotiatedPrice'] = (($l['negotiatedPrice'] * $l['volume']) / $current) * $newTotal / $l['volume'];
            return $l;
        }, $lines);
    }

    /**
     * Validações para enviar a negociação (Odin — "Finalizar compra"). Datas ISO yyyy-mm-dd.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array{code: string, message: string, productId?: string}>
     */
    public static function validate(array $lines, string $dueDate, string $today): array
    {
        $issues = [];
        if ($dueDate < $today) {
            $issues[] = ['code' => 'VENCIMENTO_PASSADO', 'message' => 'Data de vencimento anterior a hoje'];
        }
        $anyVolume = false;
        foreach ($lines as $l) {
            $anyVolume = $anyVolume || $l['volume'] > 0;
        }
        if (!$anyVolume) {
            $issues[] = ['code' => 'SEM_VOLUME', 'message' => 'Nenhum produto com volume'];
        }
        foreach ($lines as $l) {
            $id = $l['productId'];
            $pkg = (float) $l['packageMultiple'];
            if ($pkg > 0 && abs($l['volume'] / $pkg - round($l['volume'] / $pkg)) > 1e-9) {
                $issues[] = ['code' => 'MULTIPLO_EMBALAGEM', 'message' => "{$l['productName']}: volume não é múltiplo da embalagem", 'productId' => $id];
            }
            if ($l['kind'] === self::OFERTA) {
                if (isset($l['volumeMin']) && $l['volume'] + 1e-9 < $l['volumeMin']) {
                    $issues[] = ['code' => 'ABAIXO_MS_OFERTA', 'message' => "{$l['productName']}: volume abaixo do mínimo exigido pela oferta", 'productId' => $id];
                }
                if (isset($l['volumeMax']) && $l['volume'] - 1e-9 > $l['volumeMax']) {
                    $issues[] = ['code' => 'ACIMA_MS_MAXIMO', 'message' => "{$l['productName']}: volume acima do máximo da oferta", 'productId' => $id];
                }
            }
            if ($l['negotiatedPrice'] + 1e-9 < self::floorOf($l)) {
                $what = $l['kind'] === self::OFERTA ? 'preço oferta' : 'preço cliente';
                $issues[] = ['code' => 'PRECO_ABAIXO_PISO', 'message' => "{$l['productName']}: preço negociado abaixo do piso ({$what} menos a sua autonomia)", 'productId' => $id];
            }
        }
        $tot = self::totals($lines, 1.0);
        if ($tot['negotiated'] + 1e-6 < $tot['floor']) {
            $issues[] = ['code' => 'TOTAL_ABAIXO_PISO', 'message' => 'Total negociado abaixo do piso permitido ao seu papel'];
        }
        return $issues;
    }
}
