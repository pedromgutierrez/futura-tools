<?php

namespace App\Pricing\Engine;

/**
 * Camada de NEGOCIAÇÃO (Odin — "Negociação de oferta", "Venda transacional", "Margem e custo").
 *
 * Uma linha é OFERTA (volume limitado, preço travado no preço oferta) ou VT — venda transacional:
 * sem limite de volume, preço ≥ preço cliente, e preço oferta = preço cliente.
 *
 * @phpstan-type Line array{kind: string, slot?: string|null, productId: string, productName: string,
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
     *
     * @param array<string, mixed> $result
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    public static function linesFromOffer(array $result, array $products): array
    {
        $byId = [];
        foreach ($products as $p) {
            $byId[$p['productId']] ??= $p;
        }
        $lines = [];
        foreach ($result['items'] as $i) {
            if (empty($i['productId']) || $i['volumeFinal'] <= 0) {
                continue;
            }
            $p = $byId[$i['productId']];
            $lines[] = [
                'kind' => self::OFERTA,
                'slot' => $i['slot'],
                'productId' => $p['productId'],
                'productName' => $p['name'],
                'portfolioSegment' => $p['portfolioSegment'] ?? null,
                'packageMultiple' => (float) $p['packageMultiple'],
                'volume' => $i['volumeFinal'],
                'volumeMin' => $i['volumeMin'],
                'volumeMax' => OfferEngine::roundUpToMultiple($i['volumePotential'], (float) $p['packageMultiple']),
                'listPrice' => $i['listPriceAtDue'],
                'clientPrice' => $i['calculatedUnitPrice'],
                'offerPrice' => $i['offerPrice'],
                'negotiatedPrice' => $i['offerPrice'],
                'floorPrice' => $i['roleFloorPrice'] ?? $i['offerPrice'],
                'managementCost' => $p['managementCost'] ?? null,
            ];
        }
        return $lines;
    }

    /**
     * Linha de venda transacional: preço cliente é o menor preço possível; oferta = cliente.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function transactionalLine(array $product, float $volume, ClientProductMatrix $matrix, array $ctx): array
    {
        $m = $matrix->get($ctx['segment'], $product['productClass']);
        $interest = TimeValue::interestFraction($ctx['financial'], $ctx['dueDate'], $ctx['payment']);
        $list = TimeValue::listPriceAtDue((float) $product['listPrice'], $interest, $ctx['payment'], (float) $m['cashDiscountPct']);
        $cp = ClientProductMatrix::clientPrice($list, $m, $ctx['user'], $ctx['mode']);
        return [
            'kind' => self::VT,
            'slot' => null,
            'productId' => $product['productId'],
            'productName' => $product['name'],
            'portfolioSegment' => $product['portfolioSegment'] ?? null,
            'packageMultiple' => (float) $product['packageMultiple'],
            'volume' => $volume,
            'listPrice' => $list,
            'clientPrice' => $cp['clientPrice'],
            'offerPrice' => $cp['clientPrice'],
            'negotiatedPrice' => $cp['clientPrice'],
            'floorPrice' => empty($ctx['capTotalDiscountAtMatrixMax'])
                ? ClientProductMatrix::roleFloor($cp['clientPrice'], $m, $ctx['user'])
                : max(ClientProductMatrix::roleFloor($cp['clientPrice'], $m, $ctx['user']), ClientProductMatrix::totalDiscountCapPrice($list, $m)),
            'managementCost' => $product['managementCost'] ?? null,
        ];
    }

    /**
     * Piso negociável da linha: preço oferta (oferta) ou preço cliente (VT), já com o ajuste
     * adicional em cascata dos papéis até o do usuário (Odin V2).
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
     * @return array{priceAtBase: float, marginValue: float, marginPct: float}|null
     */
    public static function lineMargin(array $line, float $interestFactor): ?array
    {
        if (!isset($line['managementCost'])) {
            return null;
        }
        $pb = TimeValue::priceAtBase((float) $line['negotiatedPrice'], $interestFactor - 1);
        $mv = $pb - (float) $line['managementCost'];
        return ['priceAtBase' => $pb, 'marginValue' => $mv, 'marginPct' => $pb == 0.0 ? 0.0 : (100 * $mv) / $pb];
    }

    /**
     * Rodapé da tela de negociação. Fertilizantes ficam fora da margem total.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, float>
     */
    public static function totals(array $lines, float $interestFactor): array
    {
        $t = ['list' => 0.0, 'client' => 0.0, 'offer' => 0.0, 'floor' => 0.0, 'negotiated' => 0.0, 'marginValue' => 0.0, 'marginBase' => 0.0];
        foreach ($lines as $l) {
            $v = (float) $l['volume'];
            $t['list'] += $l['listPrice'] * $v;
            $t['client'] += $l['clientPrice'] * $v;
            $t['offer'] += $l['offerPrice'] * $v;
            $t['floor'] += self::floorOf($l) * $v;
            $t['negotiated'] += $l['negotiatedPrice'] * $v;
            $m = self::lineMargin($l, $interestFactor);
            if ($m && ($l['portfolioSegment'] ?? null) !== 'FERTILIZANTES') {
                $t['marginValue'] += $m['marginValue'] * $v;
                $t['marginBase'] += $m['priceAtBase'] * $v;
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
            'adjustmentValue' => $t['negotiated'] - $t['offer'],
            'adjustmentPct' => $t['offer'] == 0.0 ? 0.0 : (100 * ($t['negotiated'] - $t['offer'])) / $t['offer'],
        ];
    }

    /**
     * Edição do preço negociado total (Odin, regra 10) — redistribui proporcionalmente:
     *   novo total do item = (total do item / total) × novo total; unitário = / volume.
     * Não aceita total abaixo do piso: total da oferta, menos o ajuste adicional do papel.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public static function redistributeNegotiatedTotal(array $lines, float $newTotal): array
    {
        $current = 0.0;
        $floor = 0.0;
        foreach ($lines as $l) {
            $current += $l['negotiatedPrice'] * $l['volume'];
            $floor += self::floorOf($l) * $l['volume'];
        }
        if ($newTotal < $floor - 1e-6) {
            throw new PricingException(sprintf('Total negociado %.2f abaixo do piso permitido ao seu papel (%.2f)', $newTotal, $floor));
        }
        if ($current == 0.0) {
            return $lines;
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
                    $issues[] = ['code' => 'ABAIXO_MS_OFERTA', 'message' => "{$l['productName']}: volume abaixo do MS% exigido pela oferta", 'productId' => $id];
                }
                if (isset($l['volumeMax']) && $l['volume'] - 1e-9 > $l['volumeMax']) {
                    $issues[] = ['code' => 'ACIMA_MS_MAXIMO', 'message' => "{$l['productName']}: volume acima do MS% máximo", 'productId' => $id];
                }
            }
            if ($l['negotiatedPrice'] + 1e-9 < self::floorOf($l)) {
                $what = $l['kind'] === self::OFERTA ? 'preço oferta' : 'preço cliente';
                $issues[] = ['code' => 'PRECO_ABAIXO_PISO', 'message' => "{$l['productName']}: preço negociado abaixo do piso ({$what} com o ajuste do seu papel)", 'productId' => $id];
            }
        }
        $tot = self::totals($lines, 1.0);
        if ($tot['negotiated'] + 1e-6 < $tot['floor']) {
            $issues[] = ['code' => 'TOTAL_ABAIXO_OFERTA', 'message' => 'Total negociado abaixo do piso permitido ao seu papel'];
        }
        return $issues;
    }
}
