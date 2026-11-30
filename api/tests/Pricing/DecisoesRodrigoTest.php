<?php

namespace App\Tests\Pricing;

use App\Pricing\Engine\ClientProductMatrix;
use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\OfferEngine;
use App\Pricing\Engine\TimeValue;
use PHPUnit\Framework\TestCase;

/**
 * Regras decididas pelo Rodrigo em 04/11/2026 (docs/historico/ESPECIFICACAO-v0.1.md §7). Cada teste fixa uma.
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

    /** 3 — margem mede na data-base: juros a partir do início de cobrança não são margem. */
    public function testJurosNaoSaoMargem(): void
    {
        $l = ['kind' => 'OFERTA', 'productId' => 'P', 'productName' => 'P', 'packageMultiple' => 1, 'volume' => 1,
            'listPrice' => 120, 'clientPrice' => 110, 'offerPrice' => 100, 'negotiatedPrice' => 115.07, 'managementCost' => 85.0];
        $m = Negotiation::lineMargin($l, 1.1307);
        self::assertEqualsWithDelta(115.07 / 1.1307 - 85, $m['marginValue'], 1e-9);
    }

    /** 4 — ANTECIPAÇÃO: vencer antes do início de cobrança reduz o preço pelo tempo (mesma taxa por padrão). */
    public function testAntecipacao(): void
    {
        $f = ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2025-04-01'];
        self::assertEqualsWithDelta(-0.03, TimeValue::interestFraction($f, '2025-01-31', 'A_PRAZO'), 1e-9); // −60 dias = −2 meses
        self::assertSame('antecipação', TimeValue::label(-0.03));
        self::assertEqualsWithDelta(-0.02, TimeValue::interestFraction($f + ['monthlyAnticipationPct' => 1.0], '2025-01-31', 'A_PRAZO'), 1e-9);
        self::assertEqualsWithDelta(0.0, TimeValue::interestFraction($f + ['applyAnticipation' => false], '2025-01-31', 'A_PRAZO'), 1e-9);
        self::assertEqualsWithDelta(97.0, TimeValue::listPriceAtDue(100, -0.03, 'A_PRAZO', 0), 1e-9);
        // margem continua na data-base: 97 negociado antecipado ↔ 100 na data-base
        self::assertEqualsWithDelta(100.0, TimeValue::priceAtBase(97.0, -0.03), 1e-9);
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

        // Na negociação: o RTV pode baixar o total até o piso dele (−1%), não abaixo.
        $r = OfferEngine::price($this->entrada(500));
        $lines = Negotiation::linesFromOffer($r, $this->entrada(500)['products']);
        $tot = Negotiation::totals($lines, 1.0);
        self::assertEqualsWithDelta($tot['offer'] * 0.99, $tot['floor'], 1e-6);
        $ok = Negotiation::redistributeNegotiatedTotal($lines, $tot['offer'] * 0.995);
        self::assertSame([], Negotiation::validate($ok, '2025-01-01', '2025-01-01'));
        $this->expectException(\App\Pricing\Engine\PricingException::class);
        Negotiation::redistributeNegotiatedTotal($lines, $tot['offer'] * 0.985);
    }
}
