<?php

namespace App\Tests\Pricing;

use App\Pricing\Engine\OfferPricing;
use App\Pricing\Futura\EntryKits;
use PHPUnit\Framework\TestCase;

/** Kits de entrada (artifact "Novos clientes") → perfil do cliente e linhas da venda transacional. */
final class FuturaKitsTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function kits(): array
    {
        $opcao = static fn (string $nome, float $rec, float $max) => ['name' => $nome, 'massaDiscountPct' => $rec, 'massaMaxDiscountPct' => $max,
            'items' => [['code' => '304LT', 'qty' => 23, 'unitPrice' => 131.22], ['code' => '302BL', 'qty' => 19, 'unitPrice' => 36.16], ['code' => '777XX', 'qty' => 1, 'unitPrice' => 1]],
            'latexPerBalde' => 2];
        return [
            'T1SE' => ['storeType' => 'T', 'porte' => 1, 'region' => 'SE', 'options' => [$opcao('Recomendado', 35, 50)]],
            'M3NE' => ['storeType' => 'M', 'porte' => 3, 'region' => 'NE', 'options' => [$opcao('Econômico', 50, 50)]],
        ];
    }

    public function testKitPeloPerfil(): void
    {
        $k = EntryKits::forProfile($this->kits(), 'M', 3, 'NE');
        $this->assertSame('M3NE', $k['key']);
        $this->assertFalse($k['assumed']['storeType']);
        // sem perfil: assume loja de tintas, microempresa — e avisa
        $k = EntryKits::forProfile($this->kits(), null, null, 'SE');
        $this->assertSame('T1SE', $k['key']);
        $this->assertTrue($k['assumed']['storeType']);
        $this->assertTrue($k['assumed']['porte']);
        $this->assertNull(EntryKits::forProfile($this->kits(), 'T', 1, null));   // sem UF/região
        $this->assertNull(EntryKits::forProfile($this->kits(), 'T', 2, 'SE'));   // combinação sem kit
    }

    public function testOpcaoViraLinhasDaVendaTransacional(): void
    {
        $op = $this->kits()['T1SE']['options'][0];
        $r = EntryKits::toLines($op, ['304LT' => 7, '302BL' => 9], ['302BL']);
        $this->assertSame([
            ['productId' => '7', 'code' => '304LT', 'volume' => 23.0, 'discountPct' => 0.0],   // látex no preço normal do porte
            ['productId' => '9', 'code' => '302BL', 'volume' => 19.0, 'discountPct' => 35.0],  // massa com o desconto recomendado
        ], $r['lines']);
        $this->assertSame(['777XX'], $r['missing']);                                          // fora da lista de preços
        $this->assertSame(50.0, EntryKits::toLines($op, ['302BL' => 9], ['302BL'], true)['lines'][0]['discountPct']);
    }

    /**
     * Oferta por META DE VOLUME (tintas): área = 1, adoção e uso 100%, "dose" = meta em embalagens.
     * O share do motor vira "% da meta" e o desconto sobe entre o gatilho e o objetivo.
     */
    public function testOfertaPorMetaDeVolume(): void
    {
        $item = static fn (string $code, float $meta, array $combos) => ['code' => $code, 'productId' => $code, 'adoptionPct' => 100, 'usePct' => 100,
            'dose' => $meta, 'msOfferPct' => 0, 'msTriggerPct' => 50, 'msObjectivePct' => 100, 'msMaxPct' => 200, 'maxDiscountPct' => 0, 'combos' => $combos];
        $prod = static fn (string $id) => ['productId' => $id, 'name' => $id, 'unit' => 'LT', 'productClass' => 'STANDARD', 'portfolioSegment' => 'TINTAS',
            'packageMultiple' => 1, 'listPrice' => 100, 'floorPrice' => 0, 'managementCost' => 60];
        $r = OfferPricing::price([
            'offer' => ['items' => [
                $item('LATEX', 40, [['type' => 'ITEM', 'ref' => 'MASSA', 'discountPct' => 4]]),
                $item('MASSA', 20, []),
            ], 'groups' => [], 'restrictions' => []],
            'products' => [$prod('LATEX'), $prod('MASSA')],
            'matrix' => [['segment' => 'OURO', 'productClass' => 'STANDARD', 'channel' => null, 'startAdjustmentPct' => 0, 'maxAdjustmentPct' => 20,
                'roleAutonomyPct' => ['NEGOCIADOR' => 2], 'cashBenefitPct' => 0]],
            'context' => ['segment' => 'OURO', 'channel' => null, 'role' => 'NEGOCIADOR', 'roleChain' => ['NEGOCIADOR'], 'autonomyMode' => 'CASCATA',
                'payment' => 'A_PRAZO', 'dueDate' => '2026-12-30', 'financial' => ['monthlyInterestPct' => 1.5, 'interestStartDate' => '2026-12-30'],
                'area' => 1, 'capTotalDiscountAtMatrixMax' => true, 'exceptionPct' => 0],
            'items' => [['code' => 'LATEX', 'volume' => 40], ['code' => 'MASSA', 'volume' => 15]],
        ]);
        $by = array_column($r['items'], null, 'code');
        $this->assertEqualsWithDelta(40.0, $by['LATEX']['volumeSuggested'], 1e-9);  // objetivo = 100% da meta
        $this->assertEqualsWithDelta(80.0, $by['LATEX']['volumePotential'], 1e-9);  // máximo = 200% da meta
        $this->assertEqualsWithDelta(75.0, $by['MASSA']['sharePct'], 1e-9);         // 15 de 20 = 75% da meta
        // massa a 75%: metade do caminho entre gatilho (50%) e objetivo (100%) → 2% de 4% no látex
        $this->assertEqualsWithDelta(2.0, $by['LATEX']['discountPct'], 1e-9);
    }
}
