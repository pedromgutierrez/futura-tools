<?php

namespace App\Tests\Pricing;

use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\PricingException;
use App\Pricing\Engine\Segmentation;
use PHPUnit\Framework\TestCase;

/** Regras da negociação do Odin: margem na data-base, redistribuição do total, validações, segmentação. */
final class NegociacaoTest extends TestCase
{
    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function linha(array $o = []): array
    {
        return $o + [
            'kind' => Negotiation::OFERTA, 'productId' => 'P', 'productName' => 'P', 'packageMultiple' => 20.0,
            'volume' => 100.0, 'listPrice' => 120.0, 'clientPrice' => 110.0, 'offerPrice' => 100.0, 'negotiatedPrice' => 100.0,
        ];
    }

    public function testMargemTrazOPrecoNegociadoADataBaseAntesDeSubtrairOCusto(): void
    {
        // Slide 13 do treinamento: preço DB 100, juros do período 13,07%, custo DB 85.
        $m = Negotiation::lineMargin($this->linha(['negotiatedPrice' => 113.07, 'managementCost' => 85.0]), 1.1307);
        self::assertEqualsWithDelta(100.0, $m['priceAtBase'], 1e-6);
        self::assertEqualsWithDelta(15.0, $m['marginValue'], 1e-6);
        self::assertEqualsWithDelta(15.0, $m['marginPct'], 1e-6);
    }

    public function testFertilizantesFicamForaDaMargemTotal(): void
    {
        $t = Negotiation::totals([
            $this->linha(['productId' => 'A', 'managementCost' => 80.0]),
            $this->linha(['productId' => 'F', 'portfolioSegment' => 'FERTILIZANTES', 'managementCost' => 99.0]),
        ], 1.0);
        self::assertEqualsWithDelta(2000.0, $t['marginValue'], 1e-6);
        self::assertEqualsWithDelta(20.0, $t['marginPct'], 1e-6);
    }

    public function testEditarOTotalRedistribuiProporcionalmente(): void
    {
        $linhas = [
            $this->linha(['productId' => 'A', 'volume' => 100.0, 'offerPrice' => 10.0, 'negotiatedPrice' => 10.0]),
            $this->linha(['productId' => 'B', 'volume' => 50.0, 'offerPrice' => 40.0, 'negotiatedPrice' => 40.0]),
        ];
        $out = Negotiation::redistributeNegotiatedTotal($linhas, 3300.0);
        self::assertEqualsWithDelta(11.0, $out[0]['negotiatedPrice'], 1e-9);
        self::assertEqualsWithDelta(44.0, $out[1]['negotiatedPrice'], 1e-9);

        $this->expectException(PricingException::class);
        Negotiation::redistributeNegotiatedTotal($linhas, 2999.0);
    }

    public function testBaixarOTotalRespeitaOPisoDeCadaItem(): void
    {
        // Negociado na lista (100); pisos diferentes: A 98 (sem desconto), B 90 (com desconto de oferta).
        $linhas = [
            $this->linha(['productId' => 'A', 'packageMultiple' => 1.0, 'volume' => 10.0, 'listPrice' => 100.0, 'offerPrice' => 100.0, 'floorPrice' => 98.0, 'negotiatedPrice' => 100.0]),
            $this->linha(['productId' => 'B', 'packageMultiple' => 1.0, 'volume' => 10.0, 'listPrice' => 100.0, 'offerPrice' => 92.0, 'floorPrice' => 90.0, 'negotiatedPrice' => 100.0]),
        ];
        $out = Negotiation::redistributeNegotiatedTotal($linhas, 1880.0); // = Σ pisos
        self::assertEqualsWithDelta(98.0, $out[0]['negotiatedPrice'], 1e-9);
        self::assertEqualsWithDelta(90.0, $out[1]['negotiatedPrice'], 1e-9);
        $out = Negotiation::redistributeNegotiatedTotal($linhas, 1940.0); // metade da folga em cada um
        self::assertEqualsWithDelta(99.0, $out[0]['negotiatedPrice'], 1e-9);
        self::assertEqualsWithDelta(95.0, $out[1]['negotiatedPrice'], 1e-9);
        self::assertSame([], Negotiation::validate($out, '2025-05-01', '2025-05-01'));
    }

    public function testValidacoesDeEnvio(): void
    {
        $codes = array_column(Negotiation::validate(
            [$this->linha(['volume' => 110.0, 'volumeMin' => 200.0, 'volumeMax' => 400.0, 'negotiatedPrice' => 99.0])],
            '2025-05-01', '2025-02-24',
        ), 'code');
        foreach (['MULTIPLO_EMBALAGEM', 'ABAIXO_MS_OFERTA', 'PRECO_ABAIXO_PISO', 'TOTAL_ABAIXO_PISO'] as $c) {
            self::assertContains($c, $codes);
        }
        // VT: piso é o preço cliente e não há limite de volume.
        self::assertSame([], Negotiation::validate(
            [$this->linha(['kind' => Negotiation::VT, 'volume' => 100000.0, 'clientPrice' => 110.0, 'offerPrice' => 110.0, 'negotiatedPrice' => 110.0])],
            '2025-05-01', '2025-02-24',
        ));
        self::assertContains('VENCIMENTO_PASSADO', array_column(Negotiation::validate([$this->linha()], '2025-01-01', '2025-02-24'), 'code'));
    }

    public function testSegmentacaoPorAreaPonderada(): void
    {
        $idx = Segmentation::index(['Soja' => 1200, 'Milho Safrinha' => 700, 'Tomate' => 10], ['Soja' => 1, 'Milho Safrinha' => 0.57, 'Tomate' => 20]);
        self::assertEqualsWithDelta(1799.0, $idx, 1e-9);
        self::assertSame('C2', Segmentation::segmentFor($idx));
        self::assertSame('VIP', Segmentation::segmentFor(3000));
        self::assertSame('C4', Segmentation::segmentFor(120));
    }
}
