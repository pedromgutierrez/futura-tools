<?php

namespace App\Pricing\Engine\Legacy;

use App\Pricing\Engine\PricingException;
use App\Pricing\Engine\TimeValue;

/**
 * Motor da OFERTA ESTRUTURADA — réplica fiel da aba "Oferta" da planilha Odin/SinAgro
 * (2008 → Adama/SIM → Sinova/Odin), validada célula a célula em 7 cenários recalculados
 * (tests/Pricing/ParidadePlanilhaOdinTest.php).
 *
 * Por item (slot) da oferta:
 *  1. área tratada potencial = área da cultura × %adoção × %uso
 *  2. volumes mín/sugerido/potencial = área tratada × dose × MS% (OFERTA/objetivo/máx)
 *     — MS% Oferta é o mínimo obrigatório para o cliente levar a oferta (Odin)
 *  3. volume final = pedido limitado a [mín, potencial], arredondado PARA CIMA na embalagem
 *  4. MS% real e desvio relativo vs objetivo (−100 = nada comprado, 0 = no objetivo)
 *  5. índice de catalisadores = desvio próprio × fator isolado
 *                             + Σ fator × desvio de outros slots (C1..C5)
 *                               (só a partir do MS% GATILHO do catalisador; abaixo dele o
 *                                catalisador conta como "nada comprado", desvio −100)
 *                             + Σ fator × desvio (em p.p.) do total de fases
 *  6. desconto = clamp(%Oferta Marca × (1 + índice/100), %mín, %máx)
 *  7. preço oferta = max(preço calculado × (1 − desconto), piso absoluto)
 *  8. piso do papel = preço oferta × Π (1 − ajuste adicional do papel), em cascata
 *     RTV → GRV → DN até o papel do usuário (Odin V2); é o limite do preço negociado
 *  9. TETO DO DESCONTO TOTAL (contexto `capTotalDiscountAtMatrixMax`): preço oferta e piso do
 *     papel nunca abaixo de lista × (1 − ajuste máximo da célula). Desligado = planilha legada.
 *
 * Decisões de regra do Rodrigo (04/11/2026) — docs/historico/ESPECIFICACAO-v0.1.md §7.
 *
 * Entrada/saída são arrays com o MESMO contrato JSON do front (chaves em camelCase),
 * para que o motor rode igual no simulador da tela e nos testes de paridade.
 */
final class OfferEngine
{
    private const EPS = 1e-9;

    /** ROUNDUP(x / múltiplo, 0) × múltiplo, tolerante a ruído de ponto flutuante. */
    public static function roundUpToMultiple(float $x, float $multiple): float
    {
        if (!($multiple > 0)) {
            return $x;
        }
        return ceil($x / $multiple - self::EPS) * $multiple;
    }

    public static function finalVolume(float $requested, float $min, float $max, float $multiple): float
    {
        $target = $requested < $min ? $min : ($requested > $max ? $max : $requested);
        return self::roundUpToMultiple($target, $multiple);
    }

    /** Oferta!FT: IF(AND(FQ>FR,FQ<FS),FQ,IF(FQ<=FR,FR,FS)). */
    public static function clampDiscount(float $raw, float $min, float $max): float
    {
        if ($raw > $min && $raw < $max) {
            return $raw;
        }
        return $raw <= $min ? $min : $max;
    }

    /**
     * @param array{offer: array<string, mixed>, products: list<array<string, mixed>>,
     *              matrix: list<array<string, mixed>>|ClientProductMatrix,
     *              context: array<string, mixed>, items?: list<array<string, mixed>>} $input
     * @return array<string, mixed> resultado no formato OfferPricingResult
     */
    public static function price(array $input): array
    {
        $offer = $input['offer'];
        $ctx = $input['context'];
        $matrix = $input['matrix'] instanceof ClientProductMatrix ? $input['matrix'] : new ClientProductMatrix($input['matrix']);

        $productById = [];
        foreach ($input['products'] as $p) {
            $productById[$p['productId']] ??= $p;
        }
        $inputBySlot = [];
        foreach ($input['items'] ?? [] as $i) {
            $inputBySlot[$i['slot']] = $i;
        }
        $phaseByNumber = [];
        foreach ($offer['phases'] as $ph) {
            $phaseByNumber[(int) $ph['phase']] = $ph;
        }
        $itemBySlot = [];
        foreach ($offer['items'] as $it) {
            $itemBySlot[$it['slot']] = $it;
        }
        $interest = TimeValue::interestFraction($ctx['financial'], $ctx['dueDate'], $ctx['payment']);

        // ── 1–4: volumes e market share, com vínculos de venda casada (memo + detecção de ciclo)
        $memo = [];
        $visiting = [];
        $evaluate = function (array $item) use (&$evaluate, &$memo, &$visiting, $itemBySlot, $phaseByNumber, $ctx, $productById, $inputBySlot): array {
            $slot = $item['slot'];
            if (isset($memo[$slot])) {
                return $memo[$slot];
            }
            if (isset($visiting[$slot])) {
                throw new PricingException("Vínculo de volume circular envolvendo {$slot}");
            }
            $visiting[$slot] = true;
            $dep = function (string $s) use ($evaluate, $itemBySlot, $slot): array {
                if (!isset($itemBySlot[$s])) {
                    throw new PricingException("Slot {$slot} vinculado a slot inexistente {$s}");
                }
                return $evaluate($itemBySlot[$s]);
            };

            $phase = $phaseByNumber[(int) $item['phase']] ?? null;
            $area = $phase ? (float) ($ctx['areaByCultureGroup'][$phase['cultureGroup']] ?? 0) : 0.0;
            $product = null;
            if (!empty($item['productId'])) {
                $product = $productById[$item['productId']] ?? null;
                if (!$product) {
                    throw new PricingException("Produto {$item['productId']} (slot {$slot}) sem preço cadastrado");
                }
            }

            $dose = (float) $item['dose'];
            $links = $item['volumeLinks'] ?? [];
            $af = $area * ((float) $item['adoptionPct'] / 100) * ((float) $item['usePct'] / 100);
            // Volume mínimo obrigatório = MS% Oferta. Na planilha original o "MS% Mínimo" fazia esse
            // papel; no Zeus o MS% Mínimo passou a ser o GATILHO de catalisação (decisão do Rodrigo).
            $volumeMin = isset($links['minFromFinalVolumeOf'])
                ? $dep($links['minFromFinalVolumeOf'])['volumeFinal']
                : $af * $dose * ((float) ($item['msOfferPct'] ?? 0) / 100);
            $volumeSuggested = isset($links['suggestedFromSuggestedOf'])
                ? $dep($links['suggestedFromSuggestedOf'])['volumeSuggested']
                : $af * $dose * ((float) $item['msObjectivePct'] / 100);
            $volumePotential = $af * $dose * ((float) $item['msMaxPct'] / 100);
            if (isset($links['maxFromShareOf'])) {
                $src = $dep($links['maxFromShareOf']['slot']);
                $volumePotential = ($src['msRealPct'] / 100) * $src['treatedAreaPotential'] * $dose * (float) $links['maxFromShareOf']['factor'];
            }
            $requested = isset($inputBySlot[$slot]['volume']) ? (float) $inputBySlot[$slot]['volume'] : $volumePotential;
            $volumeFinal = $product ? self::finalVolume($requested, $volumeMin, $volumePotential, (float) $product['packageMultiple']) : 0.0;
            $ar = $dose == 0.0 ? 0.0 : $volumeFinal / $dose;
            $msReal = $af == 0.0 ? 0.0 : (100 * $ar) / $af;
            $msObj = (float) $item['msObjectivePct'];
            $msDev = $msObj == 0.0 ? 0.0 : 100 * ($msReal / $msObj - 1);

            $r = [
                'item' => $item,
                'product' => $product,
                'treatedAreaPotential' => $af,
                'treatedAreaObjective' => $af * ($msObj / 100),
                'volumeMin' => $volumeMin,
                'volumeSuggested' => $volumeSuggested,
                'volumePotential' => $volumePotential,
                'volumeFinal' => $volumeFinal,
                'treatedAreaActual' => $ar,
                'msRealPct' => $msReal,
                'msDeviationPct' => $msDev,
            ];
            unset($visiting[$slot]);
            $memo[$slot] = $r;
            return $r;
        };
        $inter = array_map($evaluate, $offer['items']);

        // ── totais de fase (também catalisam)
        $phaseAgg = [];
        foreach ($inter as $r) {
            $ph = (int) $r['item']['phase'];
            $phaseAgg[$ph] ??= ['af' => 0.0, 'an' => 0.0, 'ar' => 0.0];
            $phaseAgg[$ph]['af'] += $r['treatedAreaPotential'];
            $phaseAgg[$ph]['an'] += $r['treatedAreaObjective'];
            $phaseAgg[$ph]['ar'] += $r['treatedAreaActual'];
        }
        $phaseDev = [];
        foreach ($phaseAgg as $ph => $a) {
            $msReal = $a['af'] == 0.0 ? 0.0 : (100 * $a['ar']) / $a['af'];
            $msObj = $a['af'] == 0.0 ? 0.0 : (100 * $a['an']) / $a['af'];
            $phaseDev[$ph] = ['msReal' => $msReal, 'msObj' => $msObj, 'dev' => $msReal - $msObj];
        }
        // Desvio de cada catalisador como ENXERGADO pelos outros itens: abaixo do MS% gatilho o
        // catalisador ainda não contribui — conta como nada comprado (−100), nunca como neutro (0),
        // para que comprar um pouco abaixo do gatilho nunca renda mais desconto que comprar acima.
        $slotDev = [];
        foreach ($inter as $r) {
            $it = $r['item'];
            if ($it['position'] === null) {
                continue;
            }
            $trigger = (float) ($it['msMinPct'] ?? 0);
            $belowTrigger = $trigger > 0 && $r['msRealPct'] + 1e-9 < $trigger && (float) $it['msObjectivePct'] > 0;
            $slotDev[$it['slot']] = $belowTrigger ? -100.0 : $r['msDeviationPct'];
        }

        // ── 5–7: catalisadores, desconto e preço
        $mode = $ctx['mode'];
        $items = [];
        foreach ($inter as $r) {
            $item = $r['item'];
            $idx = $r['msDeviationPct'] * ((float) $item['selfFactorPct'] / 100);
            foreach ($item['catalystFactorsPct'] ?? [] as $s => $f) {
                $idx += ((float) $f / 100) * ($slotDev[$s] ?? 0.0);
            }
            foreach ($item['phaseTotalFactorsPct'] ?? [] as $ph => $f) {
                $idx += ((float) $f / 100) * ($phaseDev[(int) $ph]['dev'] ?? 0.0);
            }

            $base = [
                'slot' => $item['slot'],
                'treatedAreaPotential' => $r['treatedAreaPotential'],
                'volumeMin' => $r['volumeMin'],
                'volumeSuggested' => $r['volumeSuggested'],
                'volumePotential' => $r['volumePotential'],
                'msRealPct' => $r['msRealPct'],
                'msDeviationPct' => $r['msDeviationPct'],
                'catalystIndexPct' => $idx,
            ];
            $product = $r['product'];
            if (!$product) {
                $items[] = $base + [
                    'productId' => null, 'productName' => null, 'volumeFinal' => 0.0,
                    'listPriceAtDue' => 0.0, 'minPrice' => 0.0, 'clientPrice' => 0.0, 'initialCollectivePrice' => 0.0,
                    'calculatedUnitPrice' => 0.0, 'offerDiscountPct' => 0.0, 'offerPrice' => 0.0, 'roleFloorPrice' => 0.0,
                    'totalWithoutOffer' => 0.0, 'totalWithOffer' => 0.0, 'offerSavings' => 0.0,
                ];
                continue;
            }
            $m = $matrix->get($ctx['segment'], $product['productClass']);
            $listAtDue = TimeValue::listPriceAtDue((float) $product['listPrice'], $interest, $ctx['payment'], (float) $m['cashDiscountPct']);
            $cp = ClientProductMatrix::clientPrice(
                $listAtDue, $m, $ctx['user'], $mode,
                (float) ($inputBySlot[$item['slot']]['individualAdjustmentPct'] ?? 0),
                (float) ($ctx['approvedCollectiveAdjustmentPct'] ?? 0),
            );
            $raw = (float) $product['offerBaseDiscountPct'] * (1 + $idx / 100);
            $discount = self::clampDiscount($raw, (float) $product['offerMinDiscountPct'], (float) $product['offerMaxDiscountPct']);
            $discounted = $cp['calculatedUnitPrice'] * (1 - $discount / 100);
            $offerPrice = $discounted < (float) $product['floorPrice'] ? (float) $product['floorPrice'] : $discounted;
            $roleFloor = ClientProductMatrix::roleFloor($offerPrice, $m, $ctx['user']);
            $capPrice = null;
            $capped = false;
            if (!empty($ctx['capTotalDiscountAtMatrixMax'])) {
                $capPrice = ClientProductMatrix::totalDiscountCapPrice($listAtDue, $m);
                if ($offerPrice < $capPrice) {
                    $offerPrice = $capPrice;
                    $capped = true;
                }
                $roleFloor = max($roleFloor, $capPrice);
            }
            $basePrice = $mode === ClientProductMatrix::INDIVIDUAL ? $cp['clientPrice'] : $cp['initialCollectivePrice'];
            $without = $basePrice * $r['volumeFinal'];
            $with = $offerPrice * $r['volumeFinal'];

            $items[] = $base + [
                'productId' => $product['productId'],
                'productName' => $product['name'],
                'volumeFinal' => $r['volumeFinal'],
                'listPriceAtDue' => $listAtDue,
                'minPrice' => $cp['minPrice'],
                'clientPrice' => $cp['clientPrice'],
                'initialCollectivePrice' => $cp['initialCollectivePrice'],
                'calculatedUnitPrice' => $cp['calculatedUnitPrice'],
                'amiPct' => $cp['amiPct'],
                'offerDiscountPct' => $discount,
                'offerPrice' => $offerPrice,
                'roleFloorPrice' => $roleFloor,
                'totalDiscountCapPrice' => $capPrice,
                'cappedByMatrixMax' => $capped,
                // desconto de oferta efetivamente aplicado (pode ser menor que o nominal quando o teto atua)
                'effectiveOfferDiscountPct' => $cp['calculatedUnitPrice'] > 0 ? 100 * (1 - $offerPrice / $cp['calculatedUnitPrice']) : 0.0,
                'totalWithoutOffer' => $without,
                'totalWithOffer' => $with,
                'offerSavings' => $without - $with,
            ];
        }

        ksort($phaseAgg);
        $phaseTotals = [];
        foreach ($phaseAgg as $ph => $a) {
            $tw = $twith = 0.0;
            foreach ($items as $k => $it) {
                if ((int) $inter[$k]['item']['phase'] === $ph) {
                    $tw += $it['totalWithoutOffer'];
                    $twith += $it['totalWithOffer'];
                }
            }
            $phaseTotals[] = [
                'phase' => $ph,
                'treatedAreaPotential' => $a['af'],
                'treatedAreaObjective' => $a['an'],
                'treatedAreaActual' => $a['ar'],
                'msRealPct' => $phaseDev[$ph]['msReal'],
                'msObjectivePct' => $phaseDev[$ph]['msObj'],
                'msDeviationPts' => $phaseDev[$ph]['dev'],
                'totalWithoutOffer' => $tw,
                'totalWithOffer' => $twith,
            ];
        }

        $totalWithout = array_sum(array_column($items, 'totalWithoutOffer'));
        $totalWith = array_sum(array_column($items, 'totalWithOffer'));
        $savings = $totalWithout - $totalWith;
        return [
            'items' => $items,
            'phaseTotals' => $phaseTotals,
            'interestFactor' => 1 + $interest,
            'totalWithoutOffer' => $totalWithout,
            'totalWithOffer' => $totalWith,
            'offerSavings' => $savings,
            'offerSavingsPct' => $totalWithout == 0.0 ? 0.0 : (100 * $savings) / $totalWithout,
        ];
    }
}
