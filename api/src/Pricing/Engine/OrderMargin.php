<?php

namespace App\Pricing\Engine;

/**
 * MARGEM DO PEDIDO (Futura Tintas — regra do simulador do artifact "Novos clientes").
 *
 * A margem é a de CONTRIBUIÇÃO sobre a RECEITA LÍQUIDA do pedido inteiro:
 *     receita líquida  RL = Σ preço negociado (data-base) × (1 − PIS/COFINS) × volume
 *     custo            CU = Σ custo gerencial × volume
 *     margem           m  = (RL − CU) ÷ RL
 * Sinal (o comercial vê só o sinal, não o número): m ≥ ideal → OK; m ≥ mínima → LIMITE; senão ABAIXO.
 *
 * Folga (piso p = margem mínima): S = Σ [(1 − p) × RL_i − CU_i].
 *  - S ≥ 0: ainda cabe S ÷ ((1 − p)(1 − imposto)) de desconto, em preço sem ICMS na data-base;
 *  - S < 0: faltam −S de contribuição; sugere quanto de cada produto rentável fecharia a conta.
 * Produto de DESCONTO LIVRE (massa): o maior desconto que o pedido sustenta, em degraus de 5%,
 * entre 0 e o teto do produto, com o resto do pedido como está.
 *
 * Linhas sem custo gerencial ficam fora (não dá para medir) e são listadas em `withoutCost`.
 */
final class OrderMargin
{
    public const OK = 'OK';
    public const LIMITE = 'LIMITE';
    public const ABAIXO = 'ABAIXO';
    public const STEP = 0.05;

    /**
     * @param list<array<string, mixed>> $lines linhas da negociação (negotiatedPrice, listPrice, volume, managementCost…)
     * @return array<string, mixed>
     */
    public static function evaluate(array $lines, float $interestFactor, float $taxPct, float $minPct, float $idealPct): array
    {
        $tax = $taxPct / 100;
        $p = $minPct / 100;
        $rl = 0.0;
        $cu = 0.0;
        $slack = 0.0;
        $withoutCost = [];
        $perUnitContribution = [];
        foreach ($lines as $l) {
            $v = (float) $l['volume'];
            if ($v <= 0) {
                continue;
            }
            if (!isset($l['managementCost'])) {
                $withoutCost[] = $l['productName'];
                continue;
            }
            $net = self::net((float) $l['negotiatedPrice'], $interestFactor, $tax);
            $c = (float) $l['managementCost'];
            $rl += $net * $v;
            $cu += $c * $v;
            $slack += ((1 - $p) * $net - $c) * $v;
            $perUnitContribution[] = ['productId' => $l['productId'], 'productName' => $l['productName'], 'contribution' => (1 - $p) * $net - $c];
        }
        $m = $rl > 0 ? ($rl - $cu) / $rl : 0.0;
        $status = $rl <= 0 ? null : ($m >= $idealPct / 100 - 1e-9 ? self::OK : ($m >= $p - 1e-9 ? self::LIMITE : self::ABAIXO));

        $out = [
            'status' => $status,
            'marginPct' => 100 * $m,
            'minPct' => $minPct,
            'idealPct' => $idealPct,
            'netRevenue' => $rl,
            'cost' => $cu,
            // Desconto adicional que ainda cabe (preço sem ICMS, na data-base), na margem mínima.
            'room' => $slack >= 0 ? $slack / ((1 - $p) * (1 - $tax)) : 0.0,
            'shortfall' => $slack < 0 ? -$slack : 0.0,
            'suggestions' => [],
            'withoutCost' => $withoutCost,
            'freeDiscount' => [],
        ];
        if ($slack < 0) {
            usort($perUnitContribution, static fn ($a, $b) => $b['contribution'] <=> $a['contribution']);
            foreach (\array_slice(array_filter($perUnitContribution, static fn ($x) => $x['contribution'] > 0), 0, 2) as $x) {
                $out['suggestions'][] = ['productId' => $x['productId'], 'productName' => $x['productName'], 'addVolume' => (int) ceil(-$slack / $x['contribution'])];
            }
        }
        foreach ($lines as $i => $l) {
            if (isset($l['freeDiscountMaxPct']) && (float) $l['volume'] > 0 && isset($l['managementCost'])) {
                $out['freeDiscount'][] = [
                    'productId' => $l['productId'],
                    'productName' => $l['productName'],
                    'maxPct' => 100 * self::maxFreeDiscount($lines, $i, $interestFactor, $tax, $p),
                    'recommendedPct' => 100 * self::maxFreeDiscount($lines, $i, $interestFactor, $tax, $idealPct / 100),
                    'capPct' => (float) $l['freeDiscountMaxPct'],
                ];
            }
        }
        return $out;
    }

    /**
     * Maior desconto sobre a LISTA da linha `$idx` (fração, degraus de 5%) que mantém a margem do
     * pedido em `$floor`, com as outras linhas como estão. Limitado a [0, teto da linha].
     *
     * @param list<array<string, mixed>> $lines
     */
    public static function maxFreeDiscount(array $lines, int $idx, float $interestFactor, float $tax, float $floor): float
    {
        $rlOthers = 0.0;
        $cuAll = 0.0;
        foreach ($lines as $j => $l) {
            if (!isset($l['managementCost']) || (float) $l['volume'] <= 0) {
                continue;
            }
            $cuAll += (float) $l['managementCost'] * (float) $l['volume'];
            if ($j !== $idx) {
                $rlOthers += self::net((float) $l['negotiatedPrice'], $interestFactor, $tax) * (float) $l['volume'];
            }
        }
        $m = $lines[$idx];
        $pM = self::net((float) $m['listPrice'], $interestFactor, $tax) * (float) $m['volume'];
        if ($pM <= 0) {
            return 0.0;
        }
        // (RL_outros + pM(1 − x)) × (1 − floor) ≥ CU  →  x ≤ 1 − (CU/(1 − floor) − RL_outros)/pM
        $x = 1 - ($cuAll / (1 - $floor) - $rlOthers) / $pM;
        $cap = (float) ($m['freeDiscountMaxPct'] ?? 100) / 100;
        return max(0.0, min($cap, floor($x / self::STEP + 1e-9) * self::STEP));
    }

    private static function net(float $priceAtDue, float $interestFactor, float $tax): float
    {
        return TimeValue::priceAtBase($priceAtDue, $interestFactor - 1) * (1 - $tax);
    }
}
