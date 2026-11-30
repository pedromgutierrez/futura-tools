<?php

namespace App\Tests\Pricing;

use App\Pricing\Engine\Autonomy;
use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\OfferPricing;
use App\Pricing\Engine\PriceMatrix;
use App\Pricing\Engine\PricingException;
use App\Pricing\Engine\TimeValue;
use PHPUnit\Framework\TestCase;

/**
 * Motor v2 (especificação v2 §3–§8). Sem exemplo real do Odin, os cenários são CONSTRUÍDOS a partir
 * das evidências: slide 12 do treinamento (Verdavis 6% = 1% Priori Xtra + 5% Biozyme), Verdavis VIP
 * parado 10% abaixo da lista (teto da matriz) e as decisões do Rodrigo de 04/11.
 */
final class MotorV2Test extends TestCase
{
    private function produto(string $id, float $lista = 100, string $classe = 'B'): array
    {
        return ['productId' => $id, 'name' => $id, 'unit' => 'L', 'productClass' => $classe, 'portfolioSegment' => 'DEFENSIVOS',
            'packageMultiple' => 1, 'listPrice' => $lista, 'floorPrice' => 0, 'managementCost' => 70];
    }

    private function item(string $code, array $extra = []): array
    {
        return $extra + ['code' => $code, 'productId' => $code, 'adoptionPct' => 100, 'usePct' => 100, 'dose' => 1,
            'msOfferPct' => 0, 'msTriggerPct' => 10, 'msObjectivePct' => 50, 'msMaxPct' => 100, 'maxDiscountPct' => 0, 'combos' => []];
    }

    private function celula(array $extra = []): array
    {
        return $extra + ['segment' => 'VIP', 'productClass' => 'B', 'channel' => null, 'startAdjustmentPct' => 0, 'maxAdjustmentPct' => 30,
            'roleAutonomyPct' => ['CONSULTOR' => 2, 'GERENTE' => 3, 'DIRETOR' => 5], 'cashBenefitPct' => 4];
    }

    private function contexto(array $extra = []): array
    {
        return $extra + ['segment' => 'VIP', 'channel' => null, 'role' => 'CONSULTOR', 'roleChain' => ['CONSULTOR', 'GERENTE', 'DIRETOR'],
            'autonomyMode' => 'CASCATA', 'payment' => 'A_PRAZO', 'dueDate' => '2025-01-01',
            'financial' => ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2025-01-01'],
            'area' => 1000, 'capTotalDiscountAtMatrixMax' => true, 'exceptionPct' => 0];
    }

    /** Slide 12: Verdavis catalisado por Priori Xtra (1%) e Biozyme (5%). */
    private function entradaVerdavis(float $shareBiozyme = 50, float $sharePriori = 50, array $verdavis = [], array $groups = []): array
    {
        return [
            'offer' => [
                'items' => [
                    $this->item('VERDAVIS', $verdavis + ['combos' => [
                        ['type' => 'ITEM', 'ref' => 'PRIORI', 'discountPct' => 1],
                        ['type' => 'ITEM', 'ref' => 'BIOZYME', 'discountPct' => 5],
                    ]]),
                    $this->item('PRIORI'),
                    $this->item('BIOZYME'),
                ],
                'groups' => $groups,
                'restrictions' => [],
            ],
            'products' => [$this->produto('VERDAVIS'), $this->produto('PRIORI'), $this->produto('BIOZYME')],
            'matrix' => [$this->celula()],
            'context' => $this->contexto(),
            'items' => [
                ['code' => 'VERDAVIS', 'volume' => 500],
                ['code' => 'PRIORI', 'volume' => 10 * $sharePriori],
                ['code' => 'BIOZYME', 'volume' => 10 * $shareBiozyme],
            ],
        ];
    }

    private function itemDe(array $r, string $code): array
    {
        return array_column($r['items'], null, 'code')[$code];
    }

    public function testExemploDoTreinamentoSomaAsContribuicoes(): void
    {
        $v = $this->itemDe(OfferPricing::price($this->entradaVerdavis()), 'VERDAVIS');
        self::assertEqualsWithDelta(6.0, $v['discountPct'], 1e-9);
        self::assertEqualsWithDelta(1.0, $v['contributions'][0]['contributionPct'], 1e-9);
        self::assertEqualsWithDelta(5.0, $v['contributions'][1]['contributionPct'], 1e-9);
        self::assertEqualsWithDelta(94.0, $v['offerPrice'], 1e-9);
    }

    public function testProgressoLinearEntreGatilhoEObjetivo(): void
    {
        // Biozyme a 30%: metade do caminho entre gatilho 10 e objetivo 50 → 2,5% + 1% do Priori.
        self::assertEqualsWithDelta(3.5, $this->itemDe(OfferPricing::price($this->entradaVerdavis(30)), 'VERDAVIS')['discountPct'], 1e-9);
        // Acima do objetivo não rende mais.
        self::assertEqualsWithDelta(6.0, $this->itemDe(OfferPricing::price($this->entradaVerdavis(90)), 'VERDAVIS')['discountPct'], 1e-9);
        self::assertEqualsWithDelta(0.5, OfferPricing::progress(30, 10, 50), 1e-12);
        self::assertEqualsWithDelta(1.0, OfferPricing::progress(50, 50, 50), 1e-12);
        self::assertEqualsWithDelta(0.0, OfferPricing::progress(0, 0, 0), 1e-12);
    }

    public function testAbaixoDoGatilhoOuNaoCompradoNaoContribui(): void
    {
        self::assertEqualsWithDelta(1.0, $this->itemDe(OfferPricing::price($this->entradaVerdavis(9)), 'VERDAVIS')['discountPct'], 1e-9);
        self::assertEqualsWithDelta(1.0, $this->itemDe(OfferPricing::price($this->entradaVerdavis(0)), 'VERDAVIS')['discountPct'], 1e-9);
        // Monotônico: mais share nunca rende menos desconto.
        $prev = -1.0;
        foreach ([0, 5, 10, 15, 25, 40, 50, 70, 100] as $s) {
            $d = $this->itemDe(OfferPricing::price($this->entradaVerdavis($s)), 'VERDAVIS')['discountPct'];
            self::assertTrue($d + 1e-12 >= $prev, "share {$s}");
            $prev = $d;
        }
    }

    public function testDescontoMaximoDoItemLimitaASoma(): void
    {
        $v = $this->itemDe(OfferPricing::price($this->entradaVerdavis(50, 50, ['maxDiscountPct' => 4])), 'VERDAVIS');
        self::assertEqualsWithDelta(6.0, $v['rawDiscountPct'], 1e-9);
        self::assertEqualsWithDelta(4.0, $v['discountPct'], 1e-9);
    }

    public function testGrupoComoCatalisador(): void
    {
        $in = $this->entradaVerdavis(10, 50, [], [['code' => 'TS', 'name' => 'Tratamento de sementes', 'items' => ['PRIORI', 'BIOZYME']]]);
        $in['offer']['items'][0]['combos'] = [['type' => 'GRUPO', 'ref' => 'TS', 'discountPct' => 6]];
        $r = OfferPricing::price($in);
        $g = $r['groups'][0];
        self::assertEqualsWithDelta(30.0, $g['sharePct'], 1e-9);      // (500 + 100) ÷ 2000 ha tratados
        self::assertEqualsWithDelta(10.0, $g['msTriggerPct'], 1e-9);  // média ponderada pela área
        self::assertEqualsWithDelta(50.0, $g['msObjectivePct'], 1e-9);
        self::assertEqualsWithDelta(3.0, $this->itemDe($r, 'VERDAVIS')['discountPct'], 1e-9);
    }

    public function testItemCatalisadorDeSiMesmo(): void
    {
        $in = $this->entradaVerdavis();
        $in['offer']['items'][1]['combos'] = [['type' => 'ITEM', 'ref' => 'PRIORI', 'discountPct' => 8]];
        $in['items'][1]['volume'] = 400; // 40%: 3/4 do caminho
        self::assertEqualsWithDelta(6.0, $this->itemDe(OfferPricing::price($in), 'PRIORI')['discountPct'], 1e-9);
    }

    public function testVolumeSugeridoPadraoEArredondamentoNaEmbalagem(): void
    {
        $in = $this->entradaVerdavis();
        $in['items'] = [];
        $in['products'][0]['packageMultiple'] = 20;
        $in['offer']['items'][0]['dose'] = 0.33;            // 1000 ha × 0,33 × 50% = 165 → 180
        $v = $this->itemDe(OfferPricing::price($in), 'VERDAVIS');
        self::assertEqualsWithDelta(180.0, $v['volumeSuggested'], 1e-9);
        self::assertEqualsWithDelta(180.0, $v['volumeFinal'], 1e-9);
        self::assertEqualsWithDelta(340.0, $v['volumePotential'], 1e-9); // 330 → 340
        self::assertEqualsWithDelta(100 * 180 / 330, $v['sharePct'], 1e-9);
    }

    public function testHierarquiaDePrecoETetoDaMatriz(): void
    {
        $in = $this->entradaVerdavis();
        $in['matrix'] = [$this->celula(['startAdjustmentPct' => 4.5, 'maxAdjustmentPct' => 10])];
        $v = $this->itemDe(OfferPricing::price($in), 'VERDAVIS');
        self::assertEqualsWithDelta(100.0, $v['listPriceAtDue'], 1e-9);
        self::assertEqualsWithDelta(95.5, $v['clientPrice'], 1e-9);
        self::assertEqualsWithDelta(90.0, $v['offerPrice'], 1e-9);     // 95,5 × 0,94 = 89,77 → teto 90
        self::assertTrue($v['cappedByMatrixMax']);
        self::assertEqualsWithDelta(90.0, $v['floorPrice'], 1e-9);     // sem espaço para autonomia
        self::assertSame('TETO_MATRIZ', $v['floorLimitedBy']);

        $in['context']['capTotalDiscountAtMatrixMax'] = false;
        $v = $this->itemDe(OfferPricing::price($in), 'VERDAVIS');
        self::assertEqualsWithDelta(95.5 * 0.94, $v['offerPrice'], 1e-9);
        self::assertFalse($v['cappedByMatrixMax']);
    }

    public function testAutonomiaCascataTetoLimiteDaOfertaEExcecao(): void
    {
        $cell = $this->celula();
        $ctx = $this->contexto(['role' => 'GERENTE']);
        self::assertEqualsWithDelta(100 * (1 - 0.98 * 0.97), Autonomy::effectivePct($cell, $ctx), 1e-9);  // 4,94%
        self::assertEqualsWithDelta(3.0, Autonomy::effectivePct($cell, ['autonomyMode' => 'TETO'] + $ctx), 1e-9);
        self::assertEqualsWithDelta(2.0, Autonomy::effectivePct($cell, $this->contexto()), 1e-9);
        self::assertEqualsWithDelta(0.0, Autonomy::effectivePct($cell, ['role' => null] + $ctx), 1e-9);
        // Limite da oferta: vale o menor entre oferta e matriz.
        self::assertEqualsWithDelta(100 * (1 - 0.98 * 0.99), Autonomy::effectivePct($cell, $ctx, ['roleAutonomyCapPct' => ['GERENTE' => 1]]), 1e-9);
        self::assertEqualsWithDelta(0.0, Autonomy::effectivePct($cell, $ctx, ['noExtraAutonomy' => true]), 1e-9);

        $f = Autonomy::floor(100, $cell, ['exceptionPct' => 2] + $this->contexto(), null, 70.0);
        self::assertEqualsWithDelta(100 * 0.98 * 0.98, $f['floorPrice'], 1e-9);
        self::assertNull($f['floorLimitedBy']);
        $f = Autonomy::floor(100, $cell, ['exceptionPct' => 2] + $this->contexto(), ['noExtraAutonomy' => true], 70.0);
        self::assertEqualsWithDelta(100.0, $f['floorPrice'], 1e-9);
        $f = Autonomy::floor(100, $cell, ['exceptionPct' => 10] + $this->contexto(), null, 95.0);
        self::assertEqualsWithDelta(95.0, $f['floorPrice'], 1e-9);
        self::assertSame('TETO_MATRIZ', $f['floorLimitedBy']);
    }

    public function testNegociadoComecaNaListaEAjusteEContraALista(): void
    {
        $in = $this->entradaVerdavis();
        $r = OfferPricing::price($in);
        $lines = Negotiation::linesFromOffer($r, $in['products']);
        foreach ($lines as $l) {
            self::assertEqualsWithDelta($l['listPrice'], $l['negotiatedPrice'], 1e-9);
        }
        $t = Negotiation::totals($lines, 1.0);
        self::assertEqualsWithDelta(0.0, $t['adjustmentPct'], 1e-9);
        self::assertSame([], Negotiation::validate($lines, '2025-01-01', '2025-01-01'));

        // Desce até o piso (oferta − 2% do consultor): ok. Abaixo: bloqueado.
        $ok = Negotiation::redistributeNegotiatedTotal($lines, $t['floor']);
        self::assertSame([], Negotiation::validate($ok, '2025-01-01', '2025-01-01'));
        $t2 = Negotiation::totals($ok, 1.0);
        self::assertEqualsWithDelta(100 * ($t['floor'] - $t['list']) / $t['list'], $t2['adjustmentPct'], 1e-9);
        self::assertEqualsWithDelta($t['offer'] * 0.98, $t['floor'], 1e-6);
        $this->expectException(PricingException::class);
        Negotiation::redistributeNegotiatedTotal($lines, $t['floor'] - 1);
    }

    public function testPrecoNegociadoPorItem(): void
    {
        $in = $this->entradaVerdavis();
        $lines = Negotiation::linesFromOffer(OfferPricing::price($in), $in['products'], ['VERDAVIS' => 80.0]);
        $v = array_column($lines, null, 'code')['VERDAVIS'];
        self::assertEqualsWithDelta(80.0, $v['negotiatedPrice'], 1e-9);
        self::assertContains('PRECO_ABAIXO_PISO', array_column(Negotiation::validate($lines, '2025-01-01', '2025-01-01'), 'code'));
    }

    public function testVendaTransacional(): void
    {
        $m = new PriceMatrix([$this->celula(['startAdjustmentPct' => 5, 'maxAdjustmentPct' => 6])]);
        $l = Negotiation::transactionalLine($this->produto('X'), 7, $m, $this->contexto());
        self::assertEqualsWithDelta(100.0, $l['negotiatedPrice'], 1e-9);
        self::assertEqualsWithDelta(95.0, $l['offerPrice'], 1e-9);
        self::assertEqualsWithDelta(94.0, $l['floorPrice'], 1e-9);  // 95 × 0,98 = 93,1 → teto 94
        self::assertSame('TETO_MATRIZ', $l['floorLimitedBy']);
    }

    public function testCelulaPorCanalTemPrecedencia(): void
    {
        $m = new PriceMatrix([$this->celula(), $this->celula(['channel' => 'DISTRIBUIDOR', 'startAdjustmentPct' => 7])]);
        self::assertEqualsWithDelta(0.0, $m->get('VIP', 'B', 'DIRETA')['startAdjustmentPct'], 1e-9);
        self::assertEqualsWithDelta(7.0, $m->get('VIP', 'B', 'DISTRIBUIDOR')['startAdjustmentPct'], 1e-9);
        $this->expectException(PricingException::class);
        $m->get('C1', 'B');
    }

    public function testTempoEBeneficioAVista(): void
    {
        $cell = $this->celula();
        $p = $this->produto('X');
        $fin = ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2025-04-01'];
        // Antecipação: 60 dias antes do início de cobrança = −3%.
        $ctx = $this->contexto(['financial' => $fin, 'dueDate' => '2025-01-31']);
        $t = TimeValue::fractionUntil($fin, '2025-01-31');
        self::assertEqualsWithDelta(97.0, PriceMatrix::prices($p, $cell, $ctx, $t)['listPriceAtDue'], 1e-9);
        // À vista: benefício opcional, SOMADO à antecipação (desligado · fixo da safra · por célula).
        $av = ['payment' => 'A_VISTA'] + $ctx;
        self::assertEqualsWithDelta(97.0, PriceMatrix::prices($p, $cell, $av, $t)['listPriceAtDue'], 1e-9);
        self::assertEqualsWithDelta(95.0, PriceMatrix::prices($p, $cell, ['cashBenefitMode' => 'FIXO_SAFRA', 'cashBenefitSeasonPct' => 2] + $av, $t)['listPriceAtDue'], 1e-9);
        self::assertEqualsWithDelta(93.0, PriceMatrix::prices($p, $cell, ['cashBenefitMode' => 'POR_CELULA'] + $av, $t)['listPriceAtDue'], 1e-9);
        // A prazo não ganha o benefício.
        self::assertEqualsWithDelta(97.0, PriceMatrix::prices($p, $cell, ['cashBenefitMode' => 'POR_CELULA'] + $ctx, $t)['listPriceAtDue'], 1e-9);
    }

    /** Decisão do Rodrigo: juros a partir do início de cobrança não são margem. */
    public function testMargemNaDataBase(): void
    {
        $l = ['kind' => 'OFERTA', 'productId' => 'P', 'productName' => 'P', 'packageMultiple' => 1, 'volume' => 1,
            'listPrice' => 120, 'clientPrice' => 110, 'offerPrice' => 100, 'negotiatedPrice' => 115.07, 'managementCost' => 85.0];
        self::assertEqualsWithDelta(115.07 / 1.1307 - 85, Negotiation::lineMargin($l, 1.1307)['marginValue'], 1e-9);
        self::assertSame('antecipação', TimeValue::label(-0.03));
        self::assertEqualsWithDelta(100.0, TimeValue::priceAtBase(97.0, -0.03), 1e-9);
    }

    public function testReferenciasInvalidasNaOferta(): void
    {
        $in = $this->entradaVerdavis();
        $in['offer']['items'][0]['combos'][] = ['type' => 'GRUPO', 'ref' => 'NAO_EXISTE', 'discountPct' => 1];
        $this->expectException(PricingException::class);
        OfferPricing::price($in);
    }
}
