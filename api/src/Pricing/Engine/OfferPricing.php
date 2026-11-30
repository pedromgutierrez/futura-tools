<?php

namespace App\Pricing\Engine;

/**
 * Motor da OFERTA ESTRUTURADA v2 (spec v2 §5) — itens + grupos + combos, fórmula aditiva.
 *
 * Por item:
 *  1. área tratada = área da cultura × adoção × uso; volume a 100% de share = área tratada × dose
 *  2. volumes: mínimo (MS% oferta), sugerido (MS% objetivo), potencial (MS% máximo, arredondado
 *     para cima na embalagem). Volume negociado = o informado (padrão: o sugerido), arredondado
 *     para cima na embalagem. Fora de [mínimo, potencial] não é corrigido: vira pendência na
 *     validação de envio, para o consultor enxergar.
 *  3. share real = volume ÷ (área tratada × dose)
 * Por grupo: share = Σ volume ÷ dose ÷ Σ área tratada; gatilho e objetivo do grupo, se não
 * informados, são a média dos itens ponderada pela área tratada.
 *
 * Desconto do item (deduzido de B + C; a confirmar com um exemplo real do Odin):
 *   progresso(catalisador) = clamp((share − gatilho) ÷ (objetivo − gatilho), 0, 1)
 *   contribuição           = desconto do combo × progresso
 *   desconto do item       = min(Σ contribuições, desconto máximo do item)   (máximo 0 = sem teto)
 * Catalisador não comprado ou abaixo do gatilho contribui 0 ("nada comprado", decisão do Rodrigo).
 *
 * Preços: preço oferta = preço cliente × (1 − desconto), nunca abaixo do preço mínimo do produto
 * nem do teto da matriz (hipótese 2). Piso do usuário = preço oferta − autonomia − exceção (§7).
 *
 * Entrada (mesmo contrato JSON da API):
 *   offer: {items: [...], groups: [...], restrictions: {...}}
 *   products: [{productId, name, unit, productClass, portfolioSegment?, packageMultiple, listPrice, floorPrice?, managementCost?}]
 *   matrix: células (ou PriceMatrix)
 *   context: {segment, channel?, role?, roleChain, autonomyMode, payment, dueDate, financial, area,
 *             cashBenefitMode?, cashBenefitSeasonPct?, capTotalDiscountAtMatrixMax?, exceptionPct?}
 *   items: [{code, volume?}]
 */
final class OfferPricing
{
    private const EPS = 1e-9;

    public static function roundUpToMultiple(float $x, float $multiple): float
    {
        if (!($multiple > 0) || $x <= 0) {
            return max(0.0, $x);
        }
        return ceil($x / $multiple - self::EPS) * $multiple;
    }

    /** Progresso do catalisador entre o gatilho e o objetivo (0 a 1). */
    public static function progress(float $sharePct, float $triggerPct, float $objectivePct): float
    {
        if ($sharePct <= 0) {
            return 0.0;
        }
        if ($objectivePct <= $triggerPct) {
            return $sharePct + self::EPS >= $objectivePct ? 1.0 : 0.0;
        }
        return max(0.0, min(1.0, ($sharePct - $triggerPct) / ($objectivePct - $triggerPct)));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function price(array $input): array
    {
        $offer = $input['offer'];
        $ctx = $input['context'];
        $matrix = $input['matrix'] instanceof PriceMatrix ? $input['matrix'] : new PriceMatrix($input['matrix']);
        $restrictions = $offer['restrictions'] ?? [];

        $productById = [];
        foreach ($input['products'] as $p) {
            $productById[(string) $p['productId']] ??= $p;
        }
        $requested = [];
        foreach ($input['items'] ?? [] as $i) {
            $requested[(string) $i['code']] = $i;
        }
        $area = (float) ($ctx['area'] ?? 0);
        $time = TimeValue::fractionUntil($ctx['financial'], $ctx['dueDate']);

        // ── 1–3: volumes e share por item
        $vol = [];
        foreach ($offer['items'] as $it) {
            $code = (string) $it['code'];
            if (isset($vol[$code])) {
                throw new PricingException("Código de item repetido na oferta: {$code}");
            }
            $product = null;
            if (!empty($it['productId'])) {
                $product = $productById[(string) $it['productId']] ?? null;
                if (!$product) {
                    throw new PricingException("Produto do item {$code} sem preço na lista selecionada.");
                }
            }
            $pkg = $product ? (float) $product['packageMultiple'] : 0.0;
            $dose = (float) $it['dose'];
            $treated = $area * ((float) $it['adoptionPct'] / 100) * ((float) $it['usePct'] / 100);
            $full = $treated * $dose;
            $min = $full * ((float) $it['msOfferPct'] / 100);
            $suggested = self::roundUpToMultiple($full * ((float) $it['msObjectivePct'] / 100), $pkg);
            $potential = self::roundUpToMultiple($full * ((float) $it['msMaxPct'] / 100), $pkg);
            $asked = isset($requested[$code]['volume']) && $requested[$code]['volume'] !== '' && $requested[$code]['volume'] !== null
                ? (float) $requested[$code]['volume'] : $suggested;
            $final = $product ? self::roundUpToMultiple($asked, $pkg) : 0.0;
            $vol[$code] = [
                'item' => $it,
                'product' => $product,
                'treatedArea' => $treated,
                'volumeMin' => self::roundUpToMultiple($min, $pkg),
                'volumeSuggested' => $suggested,
                'volumePotential' => $potential,
                'volumeFinal' => $final,
                'sharePct' => $full > 0 ? 100 * $final / $full : 0.0,
            ];
        }

        // ── grupos
        $groups = [];
        foreach ($offer['groups'] ?? [] as $g) {
            $treated = $units = $wTrig = $wObj = 0.0;
            foreach ($g['items'] as $code) {
                if (!isset($vol[$code])) {
                    throw new PricingException("Grupo {$g['code']} referencia item inexistente {$code}.");
                }
                $v = $vol[$code];
                $treated += $v['treatedArea'];
                $dose = (float) $v['item']['dose'];
                $units += $dose > 0 ? $v['volumeFinal'] / $dose : 0.0;
                $wTrig += $v['treatedArea'] * (float) $v['item']['msTriggerPct'];
                $wObj += $v['treatedArea'] * (float) $v['item']['msObjectivePct'];
            }
            $groups[(string) $g['code']] = [
                'code' => (string) $g['code'],
                'name' => $g['name'] ?? $g['code'],
                'items' => array_values($g['items']),
                'treatedArea' => $treated,
                'sharePct' => $treated > 0 ? 100 * $units / $treated : 0.0,
                'msTriggerPct' => isset($g['msTriggerPct']) ? (float) $g['msTriggerPct'] : ($treated > 0 ? $wTrig / $treated : 0.0),
                'msObjectivePct' => isset($g['msObjectivePct']) ? (float) $g['msObjectivePct'] : ($treated > 0 ? $wObj / $treated : 0.0),
            ];
        }
        foreach ($groups as &$g) {
            $g['progress'] = self::progress($g['sharePct'], $g['msTriggerPct'], $g['msObjectivePct']);
        }
        unset($g);

        // ── desconto e preços por item
        $items = [];
        $tot = ['list' => 0.0, 'client' => 0.0, 'offer' => 0.0, 'floor' => 0.0];
        foreach ($vol as $code => $v) {
            $it = $v['item'];
            $contributions = [];
            $raw = 0.0;
            foreach ($it['combos'] ?? [] as $c) {
                $ref = (string) $c['ref'];
                if (($c['type'] ?? 'ITEM') === 'GRUPO') {
                    if (!isset($groups[$ref])) {
                        throw new PricingException("Item {$code}: grupo catalisador {$ref} não existe na oferta.");
                    }
                    $cat = $groups[$ref];
                    $name = $cat['name'];
                } else {
                    if (!isset($vol[$ref])) {
                        throw new PricingException("Item {$code}: item catalisador {$ref} não existe na oferta.");
                    }
                    $cv = $vol[$ref];
                    $cat = ['sharePct' => $cv['sharePct'], 'msTriggerPct' => (float) $cv['item']['msTriggerPct'], 'msObjectivePct' => (float) $cv['item']['msObjectivePct']];
                    $name = $cv['product']['name'] ?? $ref;
                }
                $progress = self::progress($cat['sharePct'], $cat['msTriggerPct'], $cat['msObjectivePct']);
                $contribution = (float) $c['discountPct'] * $progress;
                $raw += $contribution;
                $contributions[] = [
                    'type' => $c['type'] ?? 'ITEM', 'ref' => $ref, 'name' => $name, 'self' => ($c['type'] ?? 'ITEM') !== 'GRUPO' && $ref === $code,
                    'sharePct' => $cat['sharePct'], 'msTriggerPct' => $cat['msTriggerPct'], 'msObjectivePct' => $cat['msObjectivePct'],
                    'progress' => $progress, 'comboDiscountPct' => (float) $c['discountPct'], 'contributionPct' => $contribution,
                ];
            }
            $max = (float) ($it['maxDiscountPct'] ?? 0);
            $discount = $max > 0 ? min($raw, $max) : $raw;

            $base = [
                'code' => $code,
                'locomotive' => (bool) ($it['locomotive'] ?? false),
                'dose' => (float) $it['dose'],
                'treatedArea' => $v['treatedArea'],
                'volumeMin' => $v['volumeMin'],
                'volumeSuggested' => $v['volumeSuggested'],
                'volumePotential' => $v['volumePotential'],
                'volumeFinal' => $v['volumeFinal'],
                'sharePct' => $v['sharePct'],
                'msOfferPct' => (float) $it['msOfferPct'],
                'msTriggerPct' => (float) $it['msTriggerPct'],
                'msObjectivePct' => (float) $it['msObjectivePct'],
                'msMaxPct' => (float) $it['msMaxPct'],
                'contributions' => $contributions,
                'rawDiscountPct' => $raw,
                'maxDiscountPct' => $max,
                'discountPct' => $discount,
            ];
            $product = $v['product'];
            if (!$product) {
                $items[] = $base + ['productId' => null, 'productName' => null, 'listPriceAtDue' => 0.0, 'clientPrice' => 0.0,
                    'offerPrice' => 0.0, 'floorPrice' => 0.0, 'capPrice' => null, 'cappedByMatrixMax' => false,
                    'effectiveDiscountPct' => 0.0, 'autonomyPct' => 0.0, 'exceptionPct' => 0.0, 'floorLimitedBy' => null];
                continue;
            }
            $cell = $matrix->get($ctx['segment'], $product['productClass'], $ctx['channel'] ?? null);
            $pr = PriceMatrix::prices($product, $cell, $ctx, $time);
            $offerPrice = $pr['clientPrice'] * (1 - $discount / 100);
            $capped = false;
            if ($pr['productFloorPrice'] > 0 && $offerPrice < $pr['productFloorPrice']) {
                $offerPrice = $pr['productFloorPrice'];
            }
            if ($pr['capPrice'] !== null && $offerPrice < $pr['capPrice']) {
                $offerPrice = $pr['capPrice'];
                $capped = true;
            }
            $fl = Autonomy::floor($offerPrice, $cell, $ctx, $restrictions, $pr['capPrice'], $pr['productFloorPrice']);
            $q = $v['volumeFinal'];
            $tot['list'] += $pr['listPriceAtDue'] * $q;
            $tot['client'] += $pr['clientPrice'] * $q;
            $tot['offer'] += $offerPrice * $q;
            $tot['floor'] += $fl['floorPrice'] * $q;

            $items[] = $base + [
                'productId' => (string) $product['productId'],
                'productName' => $product['name'],
                'unit' => $product['unit'] ?? null,
                'packageMultiple' => (float) $product['packageMultiple'],
                'portfolioSegment' => $product['portfolioSegment'] ?? null,
                'productClass' => $product['productClass'],
                'listPriceAtDue' => $pr['listPriceAtDue'],
                'cashBenefitPct' => $pr['cashBenefitPct'],
                'clientPrice' => $pr['clientPrice'],
                'offerPrice' => $offerPrice,
                'capPrice' => $pr['capPrice'],
                'cappedByMatrixMax' => $capped,
                // desconto de oferta efetivo sobre o preço cliente (menor que o nominal se o teto atuou)
                'effectiveDiscountPct' => $pr['clientPrice'] > 0 ? 100 * (1 - $offerPrice / $pr['clientPrice']) : 0.0,
            ] + $fl;
        }

        return [
            'items' => $items,
            'groups' => array_values($groups),
            'timeFraction' => $time,
            'interestFactor' => 1 + $time,
            'totals' => $tot + [
                'savingsVsClient' => $tot['client'] - $tot['offer'],
                'discountVsListPct' => $tot['list'] > 0 ? 100 * (1 - $tot['offer'] / $tot['list']) : 0.0,
            ],
        ];
    }
}
