<?php

namespace App\Tests\Pricing;

use App\Entity\Client;
use App\Entity\ClientProductMatrixEntry;
use App\Entity\PriceListItem;
use App\Pricing\ClientSegmentation;
use App\Pricing\Config\CompanySettings;
use App\Pricing\Demo\FuturaCompanyBuilder;
use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\PriceMatrix;
use App\Pricing\Engine\Segmentation;
use PHPUnit\Framework\TestCase;

/**
 * Futura Tintas: configuração (preset), segmentação por volume e venda transacional de ponta a ponta
 * com a amostra anonimizada da base de vendas (tests/Pricing/fixtures/futura-amostra.json).
 */
final class FuturaTest extends TestCase
{
    private const HOJE = '2026-12-02';

    /** @return array<string, mixed> */
    private function futura(): array
    {
        $seed = json_decode((string) file_get_contents(__DIR__ . '/fixtures/futura-amostra.json'), true);
        $f = FuturaCompanyBuilder::build($seed, new \DateTimeImmutable(self::HOJE));
        $id = 1;
        foreach ($f['products'] as $p) {
            (new \ReflectionProperty($p, 'id'))->setValue($p, $id++);
        }
        return $f;
    }

    public function testPresetFuturaEValidoESemCultura(): void
    {
        $cfg = CompanySettings::futura();
        $this->assertSame([], $cfg->problems());
        $this->assertSame(CompanySettings::SEGMENTACAO_VOLUME, $cfg->segmentationBasis());
        $this->assertFalse($cfg->requiresCulture());
        $this->assertSame('Período', $cfg->periodLabel());
        $this->assertSame(['NEGOCIADOR', 'SUPERVISOR', 'GERENTE', 'DIRETOR'], $cfg->roleChain());
        $this->assertSame(1, $cfg->minDeliveryDays('TINTAS'));
    }

    public function testPadraoDoAgroContinuaPorArea(): void
    {
        $cfg = CompanySettings::defaults();
        $this->assertSame(CompanySettings::SEGMENTACAO_AREA, $cfg->segmentationBasis());
        $this->assertTrue($cfg->requiresCulture());
        $this->assertSame(20, $cfg->minDeliveryDays('FERTILIZANTES'));
    }

    public function testSegmentacaoPorVolumeAnualizado(): void
    {
        $this->assertEqualsWithDelta(3000.0, Segmentation::volumeIndex(2000, 8), 1e-9);
        $bands = CompanySettings::futura()->segmentBands();
        $this->assertSame('BRONZE', Segmentation::segmentFor(999, $bands));
        $this->assertSame('PRATA', Segmentation::segmentFor(1000, $bands));
        $this->assertSame('OURO', Segmentation::segmentFor(14999, $bands));
        $this->assertSame('PLATINA', Segmentation::segmentFor(376000, $bands));
    }

    public function testSegmentoManualNaoESobrescrito(): void
    {
        $cfg = CompanySettings::futura();
        $c = (new Client())->setName('x')->setVolume12m(500)->setSegment('KEY', Client::SEGMENT_SOURCE_MANUAL);
        $this->assertSame('KEY', ClientSegmentation::apply($c, $cfg));
        $c = (new Client())->setName('y')->setVolume12m(20000);
        $this->assertSame('DIAMANTE', ClientSegmentation::apply($c, $cfg));
        $this->assertSame(Client::SEGMENT_SOURCE_CRM, $c->getSegmentSource());
        $this->assertNull(ClientSegmentation::apply((new Client())->setName('z'), $cfg)); // sem volume: não segmenta
    }

    public function testEmpresaMontadaDaBaseDeVendas(): void
    {
        $f = $this->futura();
        $cfg = $f['company']->settings();
        $this->assertSame('2026', $f['period']);
        $this->assertSame(60, \count($f['clients']));
        $this->assertSame(40, \count($f['products']));
        $this->assertSame(30, \count($f['matrix'])); // 6 segmentos × 5 classes
        foreach ($f['clients'] as $c) {
            $this->assertContains($c->getSegment(), $cfg->segmentCodes());
        }
        foreach ($f['products'] as $p) {
            $this->assertContains($p->getProductClass(), $cfg->classCodes());
            $this->assertContains($p->getPortfolioSegment(), $cfg->portfolioSegments());
        }
        // Super Rendimento STD em lata (5 gal): lista DEMO = 5 × R$ 75.
        $lata = $f['products']['304LT'];
        $item = array_values(array_filter($f['priceList']->getItems()->toArray(), static fn (PriceListItem $i) => $i->getProduct() === $lata))[0];
        $this->assertEqualsWithDelta(375.0, $item->getListPrice(), 1e-9);
        $this->assertSame('', $f['term']->getCulture());
    }

    /** @return array<string, mixed> */
    private function vt(array $f, string $segment, string $role, string $dueDate, string $payment = 'A_PRAZO'): array
    {
        $cfg = $f['company']->settings();
        $ctx = [
            'segment' => $segment, 'channel' => 'REVENDA', 'role' => $role,
            'roleChain' => $cfg->roleChain(), 'autonomyMode' => $cfg->autonomyMode(),
            'payment' => $payment, 'dueDate' => $dueDate, 'financial' => $f['term']->toEngine(),
            'cashBenefitMode' => $cfg->cashBenefitMode(), 'cashBenefitSeasonPct' => $cfg->cashBenefitPctForSeason($f['period']),
            'capTotalDiscountAtMatrixMax' => $cfg->capTotalDiscountAtMatrixMax(), 'exceptionPct' => 0,
        ];
        $matrix = new PriceMatrix(array_map(static fn (ClientProductMatrixEntry $e) => $e->toEngine(), $f['matrix']));
        $products = array_column(array_map(static fn (PriceListItem $i) => $i->toEngine(), $f['priceList']->getItems()->toArray()), null, 'productId');
        $pid = (string) $f['products']['304LT']->getId();
        return Negotiation::transactionalLine($products[$pid], 10, $matrix, $ctx);
    }

    public function testVendaTransacionalNoPrazoDaLista(): void
    {
        $f = $this->futura();
        // OURO × STANDARD: máximo 10%, partida 5%. Vencimento dentro dos 28 dias: sem juros.
        $l = $this->vt($f, 'OURO', 'NEGOCIADOR', '2026-12-30');
        $this->assertEqualsWithDelta(375.0, $l['listPrice'], 1e-9);
        $this->assertEqualsWithDelta(375.0 * 0.95, $l['clientPrice'], 1e-9);
        $this->assertEqualsWithDelta(375.0 * 0.95 * 0.98, $l['floorPrice'], 1e-9); // negociador 2%
        // Supervisor em cascata: 1 − 0,98 × 0,98 = 3,96% sobre o preço cliente.
        $s = $this->vt($f, 'OURO', 'SUPERVISOR', '2026-12-30');
        $this->assertEqualsWithDelta(375.0 * 0.95 * 0.98 * 0.98, $s['floorPrice'], 1e-9);
    }

    public function testJurosDepoisDoPrazoETetoDaMatriz(): void
    {
        $f = $this->futura();
        // 60 dias depois do início da cobrança (2026-12-30): 2 meses × 1,5% = 3%.
        $l = $this->vt($f, 'BRONZE', 'DIRETOR', '2027-02-28');
        $this->assertEqualsWithDelta(375.0 * 1.03, $l['listPrice'], 1e-9);
        // BRONZE × STANDARD: máximo 4%. Diretor em cascata (≈ 11,5%) para no teto da matriz.
        $this->assertEqualsWithDelta(375.0 * 1.03 * 0.96, $l['floorPrice'], 1e-9);
        $this->assertSame('TETO_MATRIZ', $l['floorLimitedBy']);
    }

    public function testBeneficioAVista(): void
    {
        $f = $this->futura();
        $l = $this->vt($f, 'PRATA', 'NEGOCIADOR', self::HOJE, 'A_VISTA');
        $this->assertEqualsWithDelta(375.0 * 0.98, $l['listPrice'], 1e-9); // 2% à vista no período
    }
}
