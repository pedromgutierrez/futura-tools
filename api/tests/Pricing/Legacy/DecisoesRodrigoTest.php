<?php

namespace App\Tests\Pricing\Legacy;

use App\Pricing\Engine\Legacy\ClientProductMatrix;
use App\Pricing\Engine\Legacy\OfferEngine;
use PHPUnit\Framework\TestCase;

/**
 * MOTOR LEGADO (planilha). Regras decididas pelo Rodrigo em 04/11/2026 (docs/historico/ESPECIFICACAO-v0.1.md §7). Cada teste fixa uma.
 */
final class DecisoesRodrigoTest extends TestCase
{
    /** Oferta mínima: A (catalisado por B), B catalisador com gatilho de 20%. */
    private function entrada(float $volumeB, float $gatilhoB = 20.0, array $user = []): array
    {
        $item = fn ($slot, $pos, $prod, $extra = []) => $extra + [
            'slot' => $slot, 'phase' => 1, 'position' => $pos, 'productId' => $prod,
            'adoptionPct' => 100, 'usePct' => 100, 'dose' => 1, 'msOfferPct' => 0, 'msMinPct' => 0,
            'msObjectivePct' => 50, 'msMaxPct' => 100, 'selfFactorPct' => 0,
            'catalystFactorsPct' => [], 'phaseTotalFactorsPct' => [],
        ];
        $prod = fn ($id) => ['productId' => $id, 'name' => $id, 'unit' => 'L', 'productClass' => 'B', 'packageMultiple' => 1,
            'listPrice' => 100, 'floorPrice' => 0, 'offerBaseDiscountPct' => 10, 'offerMinDiscountPct' => 0, 'offerMaxDiscountPct' => 20];
        return [
            'offer' => ['id' => 'o', 'name' => 'o', 'safra' => 's', 'culture' => 'Soja',
                'phases' => [['phase' => 1, 'name' => 'F1', 'cultureGroup' => 'Soja']],
                'items' => [
                    $item('F1C1', 1, 'A', ['catalystFactorsPct' => ['F1C2' => 100]]),
                    $item('F1C2', 2, 'B', ['msMinPct' => $gatilhoB]),
                    $item('F1C3', 3, null), // parametrizado, sem produto
                ]],
            'products' => [$prod('A'), $prod('B')],
            'matrix' => [['segment' => 'C1', 'productClass' => 'B', 'maxAdjustmentPct' => 0, 'initialIndividualAdjustmentSharePct' => 50,
                'maxCollectiveAdjustmentPct' => 0, 'collectiveOverPricePct' => 0, 'initialCollectiveAdjustmentSharePct' => 50,
                'amiPct' => ['DISTRIBUIDOR' => 0, 'RTV' => 0, 'GRV' => 0, 'DN' => 0], 'cashDiscountPct' => 0,
                'roleAdditionalAdjustmentPct' => ['RTV' => 1, 'GRV' => 2, 'DN' => 3]]],
            'context' => ['segment' => 'C1', 'user' => $user + ['name' => 'RTV', 'amiGroup' => 'RTV', 'maxIndividualAdjustmentSharePct' => 95],
                'mode' => 'COLETIVO', 'payment' => 'A_PRAZO', 'dueDate' => '2025-01-01',
                'financial' => ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2025-01-01'],
                'areaByCultureGroup' => ['Soja' => 1000]],
            'items' => [['slot' => 'F1C1', 'volume' => 500], ['slot' => 'F1C2', 'volume' => $volumeB]],
        ];
    }

    private function desconto(array $r, string $slot): float
    {
        return array_column($r['items'], null, 'slot')[$slot]['offerDiscountPct'];
    }

    /** 1 — slot parametrizado sem produto continua contando como "nada comprado" (−100). */
    public function testSlotVazioContaComoNadaComprado(): void
    {
        $in = $this->entrada(500);
        $in['offer']['items'][0]['catalystFactorsPct'] = ['F1C3' => 50];
        $r = OfferEngine::price($in);
        self::assertEqualsWithDelta(-50.0, array_column($r['items'], null, 'slot')['F1C1']['catalystIndexPct'], 1e-9);
        self::assertEqualsWithDelta(5.0, $this->desconto($r, 'F1C1'), 1e-9); // 10 × (1 − 0,5)
    }

    /** 2 — MS% mínimo é GATILHO: abaixo dele o catalisador não ajuda (conta como nada comprado). */
    public function testGatilhoDeCatalisacao(): void
    {
        // B com 15% de share (< gatilho 20%) → desvio visto por A = −100 → desconto de A no mínimo (0).
        self::assertEqualsWithDelta(0.0, $this->desconto(OfferEngine::price($this->entrada(150)), 'F1C1'), 1e-9);
        // B com 25% (≥ gatilho) → desvio real 100 × (25/50 − 1) = −50 → 10 × 0,5 = 5.
        self::assertEqualsWithDelta(5.0, $this->desconto(OfferEngine::price($this->entrada(250)), 'F1C1'), 1e-9);
        // Sem gatilho, os mesmos 15% contariam como −70 → 3. Monotônico: mais share nunca rende menos.
        self::assertEqualsWithDelta(3.0, $this->desconto(OfferEngine::price($this->entrada(150, 0.0)), 'F1C1'), 1e-9);
    }

    /** 6 — ajuste adicional por papel, em cascata sobre o preço já descontado. */
    public function testAjusteAdicionalPorPapelEmCascata(): void
    {
        $m = ['roleAdditionalAdjustmentPct' => ['RTV' => 1, 'GRV' => 2, 'DN' => 3, 'DISTRIBUIDOR' => 0.5]];
        self::assertEqualsWithDelta(99.0, ClientProductMatrix::roleFloor(100, $m, ['amiGroup' => 'RTV']), 1e-9);
        self::assertEqualsWithDelta(100 * 0.99 * 0.98, ClientProductMatrix::roleFloor(100, $m, ['amiGroup' => 'GRV']), 1e-9);
        self::assertEqualsWithDelta(100 * 0.99 * 0.98 * 0.97, ClientProductMatrix::roleFloor(100, $m, ['amiGroup' => 'DN']), 1e-9);
        self::assertEqualsWithDelta(99.5, ClientProductMatrix::roleFloor(100, $m, ['amiGroup' => 'DISTRIBUIDOR']), 1e-9);
        self::assertEqualsWithDelta(100.0, ClientProductMatrix::roleFloor(100, [], ['amiGroup' => 'DN']), 1e-9);

    }
}
