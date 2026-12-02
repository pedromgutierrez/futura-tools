<?php

namespace App\Tests\Pricing;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\PriceListItem;
use App\Pricing\Config\CompanySettings;
use App\Pricing\Demo\FuturaCompanyBuilder;
use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\OrderMargin;
use App\Pricing\Engine\PriceMatrix;
use PHPUnit\Framework\TestCase;

/**
 * Preço real da Futura (regras do artifact "Novos clientes"): índice de preço por perfil do
 * cliente, margem de contribuição sobre a receita líquida, margem do PEDIDO e desconto livre na
 * massa. Números da amostra SINTÉTICA (tests/Pricing/fixtures/futura-artifact-amostra.json).
 */
final class FuturaPrecoTest extends TestCase
{
    private const HOJE = '2026-12-02';

    /** @return array<string, mixed> */
    private function futura(): array
    {
        $seed = json_decode((string) file_get_contents(__DIR__ . '/fixtures/futura-amostra.json'), true);
        $art = json_decode((string) file_get_contents(__DIR__ . '/fixtures/futura-artifact-amostra.json'), true);
        $f = FuturaCompanyBuilder::build($seed, new \DateTimeImmutable(self::HOJE), $art);
        $id = 1;
        foreach ($f['products'] as $p) {
            (new \ReflectionProperty($p, 'id'))->setValue($p, $id++);
        }
        return $f;
    }

    /** Linha de negociação mínima para a margem do pedido. */
    private function linha(string $id, float $vol, float $list, float $neg, float $cost, ?float $free = null): array
    {
        return ['productId' => $id, 'productName' => $id, 'volume' => $vol, 'listPrice' => $list, 'negotiatedPrice' => $neg,
            'managementCost' => $cost, 'freeDiscountMaxPct' => $free];
    }

    public function testIndiceDePrecoPorPerfil(): void
    {
        $cfg = CompanySettings::futura()->with(['priceIndex' => ['T1SE' => 1.05, 'M3NE' => 0.93]]);
        $this->assertSame(['factor' => 1.05, 'key' => 'T1SE', 'matched' => true], $cfg->priceIndexFor('T', 1, 'SP'));
        $this->assertSame(['factor' => 0.93, 'key' => 'M3NE', 'matched' => true], $cfg->priceIndexFor('M', 3, 'BA'));
        $this->assertFalse($cfg->priceIndexFor('T', 2, 'SP')['matched']);      // sem índice para a combinação
        $this->assertSame(1.0, $cfg->priceIndexFor(null, 1, 'SP')['factor']);   // sem perfil: preço de referência
        $this->assertSame([], $cfg->problems());
    }

    public function testMargemDoPedidoNoIdeal(): void
    {
        // 10 latas a 100 (custo 55) + 10 baldes de massa a 40 (custo 30); PIS/COFINS 9,25%.
        $lines = [$this->linha('LATA', 10, 100, 100, 55), $this->linha('MASSA', 10, 40, 40, 30, 50)];
        $m = OrderMargin::evaluate($lines, 1.0, 9.25, 25, 30);
        // RL = 1.400 × 0,9075 = 1.270,50; CU = 850; m = 420,50 / 1.270,50
        $this->assertEqualsWithDelta(1270.5, $m['netRevenue'], 1e-9);
        $this->assertEqualsWithDelta(100 * 420.5 / 1270.5, $m['marginPct'], 1e-9);
        $this->assertSame(OrderMargin::OK, $m['status']);
        // folga na mínima: 0,75 × 1.270,50 − 850 = 102,875 → cabe 102,875 / (0,75 × 0,9075) de desconto
        $this->assertEqualsWithDelta(102.875 / (0.75 * 0.9075), $m['room'], 1e-9);
        // massa: até 35% na mínima (37,8% → degrau de 5%) e 15% recomendado (no ideal de 30%)
        $this->assertEqualsWithDelta(35.0, $m['freeDiscount'][0]['maxPct'], 1e-9);
        $this->assertEqualsWithDelta(15.0, $m['freeDiscount'][0]['recommendedPct'], 1e-9);
    }

    public function testMargemDoPedidoAbaixoSugereProdutos(): void
    {
        // massa a 50%: RL = 1.200 × 0,9075 = 1.089; m = 239 / 1.089 ≈ 21,9% → abaixo dos 25%
        $lines = [$this->linha('LATA', 10, 100, 100, 55), $this->linha('MASSA', 10, 40, 20, 30, 50)];
        $m = OrderMargin::evaluate($lines, 1.0, 9.25, 25, 30);
        $this->assertSame(OrderMargin::ABAIXO, $m['status']);
        $this->assertEqualsWithDelta(33.25, $m['shortfall'], 1e-9);
        // cada lata contribui 0,75 × 90,75 − 55 = 13,0625 → 3 latas fecham a conta; a massa não contribui
        $this->assertSame([['productId' => 'LATA', 'productName' => 'LATA', 'addVolume' => 3]], $m['suggestions']);
        $this->assertSame(0.0, $m['room']);
    }

    public function testMargemNoLimiteESemCusto(): void
    {
        // margem entre 25% e 30% → LIMITE; linha sem custo fica fora e é listada
        $lines = [$this->linha('A', 1, 100, 100, 66), ['productId' => 'X', 'productName' => 'Sem custo', 'volume' => 1, 'listPrice' => 10, 'negotiatedPrice' => 10]];
        $m = OrderMargin::evaluate($lines, 1.0, 9.25, 25, 30); // m = (90,75 − 66) / 90,75 ≈ 27,3%
        $this->assertSame(OrderMargin::LIMITE, $m['status']);
        $this->assertSame(['Sem custo'], $m['withoutCost']);
    }

    public function testMargemDaLinhaSobreReceitaLiquida(): void
    {
        $m = Negotiation::lineMargin(['negotiatedPrice' => 100.0, 'managementCost' => 55.0], 1.0, 9.25);
        $this->assertEqualsWithDelta(35.75, $m['marginValue'], 1e-9);
        $this->assertEqualsWithDelta(100 * 35.75 / 90.75, $m['marginPct'], 1e-9);
        // sem imposto continua a regra do Odin
        $this->assertEqualsWithDelta(45.0, Negotiation::lineMargin(['negotiatedPrice' => 100.0, 'managementCost' => 55.0], 1.0)['marginValue'], 1e-9);
    }

    public function testEmpresaComPrecoRealDoArtifact(): void
    {
        $f = $this->futura();
        $cfg = $f['company']->settings();
        $this->assertTrue($f['realPrices']);
        $this->assertSame('Referência 2026 (sem ICMS)', $f['priceList']->getName());
        $this->assertSame(9.25, $cfg->netRevenueTaxPct());
        $this->assertSame(['minPct' => 25.0, 'idealPct' => 30.0], $cfg->orderMargin());
        $this->assertSame(1.2, $cfg->icmsFactor('SP'));
        $this->assertSame(1.1, $cfg->icmsFactor('RS'));                  // UF sem fator: padrão
        $this->assertSame(50.0, $cfg->freeDiscountPct('302BL'));
        // produtos da base sem preço no catálogo ficam fora da lista; o só-do-catálogo entra
        $this->assertContains('999GL', array_keys($f['products']));
        $this->assertContains('309BL', $f['withoutPrice']);
        $listed = array_map(static fn (PriceListItem $i) => $i->getProduct()->getCode(), $f['priceList']->getItems()->toArray());
        $this->assertSame(6, \count($listed));
        foreach ($f['matrix'] as $cell) {
            $this->assertSame(0.0, (float) $cell->toEngine()['startAdjustmentPct']); // o índice já é o preço normal
        }
    }

    public function testCarteiraDoArtifactNoCliente(): void
    {
        $f = $this->futura();
        $byCode = [];
        foreach ($f['clients'] as $c) {
            $byCode[$c->getErpCode()] = $c;
        }
        $this->assertSame(61, \count($f['clients']));                    // 60 da base + 1 só da carteira
        $a1 = $byCode['A0001'];
        $this->assertSame('Abastecido', $a1->getPurchaseStatus());
        $this->assertSame('T', $a1->getStoreType());
        $this->assertSame(1, $a1->getPorte());
        $this->assertSame(3550308, $a1->getCityCode());
        $novo = $byCode['A9999'];
        $this->assertSame('BA', $novo->getState());                      // UF pelo município
        $this->assertEqualsWithDelta(9.0 * 1000 / 3.6 * 1.2, $novo->getVolume12m(), 1e-6);
        $this->assertSame('101', $novo->getNegotiatorCode());
    }

    /** VT de uma lata de Super Rendimento (lista 100) para um cliente T1 do Sudeste (índice 1,05). */
    public function testVendaComIndiceDePrecoEMassaLivre(): void
    {
        $f = $this->futura();
        $cfg = $f['company']->settings();
        $ctx = [
            'segment' => 'OURO', 'channel' => 'REVENDA', 'role' => 'NEGOCIADOR', 'roleChain' => $cfg->roleChain(), 'autonomyMode' => $cfg->autonomyMode(),
            'payment' => 'A_PRAZO', 'dueDate' => '2026-12-30', 'financial' => $f['term']->toEngine(),
            'cashBenefitMode' => $cfg->cashBenefitMode(), 'cashBenefitSeasonPct' => 0, 'capTotalDiscountAtMatrixMax' => true, 'exceptionPct' => 0,
            'listPriceFactor' => $cfg->priceIndexFor('T', 1, 'SP')['factor'],
        ];
        $matrix = new PriceMatrix(array_map(static fn (ClientProductMatrixEntry $e) => $e->toEngine(), $f['matrix']));
        $byCode = [];
        foreach ($f['priceList']->getItems() as $i) {
            $p = $i->toEngine();
            if (($free = $cfg->freeDiscountPct($i->getProduct()->getCode())) !== null) {
                $p['freeDiscountMaxPct'] = $free;
            }
            $byCode[$i->getProduct()->getCode()] = $p;
        }
        $lata = Negotiation::transactionalLine($byCode['304LT'], 10, $matrix, $ctx);
        $this->assertEqualsWithDelta(105.0, $lata['listPrice'], 1e-9);       // 100 × 1,05
        $this->assertEqualsWithDelta(105.0, $lata['clientPrice'], 1e-9);     // matriz parte de 0
        $this->assertEqualsWithDelta(105.0 * 0.98, $lata['floorPrice'], 1e-9); // negociador 2%
        $massa = Negotiation::transactionalLine($byCode['302BL'], 10, $matrix, $ctx);
        $this->assertEqualsWithDelta(42.0, $massa['listPrice'], 1e-9);
        $this->assertEqualsWithDelta(21.0, $massa['floorPrice'], 1e-9);      // desconto livre até 50%
        $this->assertSame('DESCONTO_LIVRE', $massa['floorLimitedBy']);
        $this->assertSame(50.0, $massa['freeDiscountMaxPct']);
    }
}
