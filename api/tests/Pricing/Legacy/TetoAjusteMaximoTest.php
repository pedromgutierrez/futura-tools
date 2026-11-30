<?php

namespace App\Tests\Pricing\Legacy;

use App\Pricing\Engine\Legacy\OfferEngine;
use PHPUnit\Framework\TestCase;

/**
 * Hipótese 2 (especificação v2 §4): o "ajuste máximo" da célula segmento × classe é o TETO do
 * desconto total sobre a lista — segmento + oferta + autonomia nunca passam dele.
 * Cenário inspirado no Verdavis do vídeo do Odin: cliente acima do objetivo, desconto travado
 * exatamente no teto.
 */
final class TetoAjusteMaximoTest extends TestCase
{
    private function entrada(bool $teto): array
    {
        $m = ['segment' => 'VIP', 'productClass' => 'B', 'maxAdjustmentPct' => 10,
            'initialIndividualAdjustmentSharePct' => 45, 'initialCollectiveAdjustmentSharePct' => 45,
            'maxCollectiveAdjustmentPct' => 0, 'collectiveOverPricePct' => 0,
            'amiPct' => ['DISTRIBUIDOR' => 0, 'RTV' => 0, 'GRV' => 0, 'DN' => 0], 'cashDiscountPct' => 0,
            'roleAdditionalAdjustmentPct' => ['RTV' => 1]];
        return [
            'offer' => ['id' => 'o', 'name' => 'o', 'safra' => 's', 'culture' => 'Soja',
                'phases' => [['phase' => 1, 'name' => 'F1', 'cultureGroup' => 'Soja']],
                'items' => [[
                    'slot' => 'F1C1', 'phase' => 1, 'position' => 1, 'productId' => 'VERDAVIS',
                    'adoptionPct' => 100, 'usePct' => 100, 'dose' => 1, 'msOfferPct' => 0, 'msMinPct' => 0,
                    'msObjectivePct' => 50, 'msMaxPct' => 100, 'selfFactorPct' => 0,
                    'catalystFactorsPct' => [], 'phaseTotalFactorsPct' => [],
                ]]],
            'products' => [['productId' => 'VERDAVIS', 'name' => 'VERDAVIS', 'unit' => 'L', 'productClass' => 'B',
                'packageMultiple' => 1, 'listPrice' => 100, 'floorPrice' => 0,
                'offerBaseDiscountPct' => 10, 'offerMinDiscountPct' => 0, 'offerMaxDiscountPct' => 20]],
            'matrix' => [$m],
            'context' => ['segment' => 'VIP', 'user' => ['name' => 'RTV', 'amiGroup' => 'RTV', 'maxIndividualAdjustmentSharePct' => 95],
                'mode' => 'COLETIVO', 'payment' => 'A_PRAZO', 'dueDate' => '2025-01-01',
                'financial' => ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2025-01-01'],
                'areaByCultureGroup' => ['Soja' => 1000], 'capTotalDiscountAtMatrixMax' => $teto],
            'items' => [['slot' => 'F1C1', 'volume' => 1000]],
        ];
    }

    public function testOfertaParaNoTetoDoAjusteMaximo(): void
    {
        $i = OfferEngine::price($this->entrada(true))['items'][0];
        self::assertEqualsWithDelta(95.5, $i['calculatedUnitPrice'], 1e-9);       // lista × (1 − 4,5%)
        self::assertEqualsWithDelta(10.0, $i['offerDiscountPct'], 1e-9);          // desconto nominal da oferta
        self::assertEqualsWithDelta(90.0, $i['offerPrice'], 1e-9);                // 95,5 × 0,9 = 85,95 → travado em 90
        self::assertTrue($i['cappedByMatrixMax']);
        self::assertEqualsWithDelta(100 * (1 - 90 / 95.5), $i['effectiveOfferDiscountPct'], 1e-9);
        self::assertEqualsWithDelta(90.0, $i['roleFloorPrice'], 1e-9);            // autonomia do RTV (−1%) não passa do teto
    }

    public function testSemTetoReproduzAPlanilhaLegada(): void
    {
        $i = OfferEngine::price($this->entrada(false))['items'][0];
        self::assertEqualsWithDelta(85.95, $i['offerPrice'], 1e-9);
        self::assertFalse($i['cappedByMatrixMax']);
    }
}
