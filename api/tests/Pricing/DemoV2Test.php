<?php

namespace App\Tests\Pricing;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\PriceListItem;
use App\Pricing\Config\CompanySettings;
use App\Pricing\Demo\DemoCompanyBuilder;
use App\Pricing\Engine\Negotiation;
use App\Pricing\Engine\OfferPricing;
use App\Pricing\Engine\PriceMatrix;
use App\Pricing\Engine\TimeValue;
use App\Pricing\OfferService;
use PHPUnit\Framework\TestCase;

/**
 * Ida e volta ENTIDADES → motor v2 com a empresa de demonstração (o mesmo que o
 * app:zeus:seed-demo grava): monta a entrada como o NegotiationCalculator faz e confere que a
 * oferta precifica de ponta a ponta, coerente com a hierarquia de preço da spec v2.
 */
final class DemoV2Test extends TestCase
{
    /** @return array<string, mixed> */
    private function demo(): array
    {
        $seed = json_decode((string) file_get_contents(__DIR__ . '/../../data/seed/odin-sinagro-soja-2425.json'), true);
        $d = DemoCompanyBuilder::build($seed, new \DateTimeImmutable('2026-11-30'));
        $id = 1;
        foreach ($d['products'] as $p) {
            (new \ReflectionProperty($p, 'id'))->setValue($p, $id++);
        }
        return $d;
    }

    /** @return array<string, mixed> */
    private function simular(array $d, int $client, string $role = 'CONSULTOR', string $payment = 'A_PRAZO', array $items = []): array
    {
        $cfg = $d['company']->settings();
        $c = $d['clients'][$client];
        $ctx = [
            'segment' => $c->getSegment(), 'channel' => $c->getChannel(), 'role' => $role,
            'roleChain' => $cfg->roleChain(), 'autonomyMode' => $cfg->autonomyMode(),
            'payment' => $payment, 'dueDate' => '2027-04-30', 'financial' => $d['term']->toEngine(),
            'area' => $c->areaByCulture($d['season'])['Soja'],
            'cashBenefitMode' => $cfg->cashBenefitMode(), 'cashBenefitSeasonPct' => $cfg->cashBenefitPctForSeason($d['season']),
            'capTotalDiscountAtMatrixMax' => $cfg->capTotalDiscountAtMatrixMax(), 'exceptionPct' => 0,
        ];
        $products = array_map(static fn (PriceListItem $i) => $i->toEngine(), $d['priceList']->getItems()->toArray());
        $r = OfferPricing::price([
            'offer' => $d['offer']->toEngine(),
            'products' => $products,
            'matrix' => new PriceMatrix(array_map(static fn (ClientProductMatrixEntry $e) => $e->toEngine(), $d['matrix'])),
            'context' => $ctx,
            'items' => $items,
        ]);
        $lines = Negotiation::linesFromOffer($r, $products);
        return ['result' => $r, 'lines' => $lines, 'totals' => Negotiation::totals($lines, $r['interestFactor']), 'ctx' => $ctx];
    }

    public function testDemoTemTaxonomiaDoOdinEOfertaValida(): void
    {
        $d = $this->demo();
        self::assertSame(['C4', 'C3', 'C2', 'C1', 'VIP', 'SKAM'], $d['company']->settings()->segmentCodes());
        self::assertSame(36, \count($d['matrix']));
        self::assertSame(25, $d['offer']->getItems()->count());   // um item por produto (a planilha repetia produtos em fases)
        self::assertSame(['FERT', 'SEM', 'DES', 'TS', 'VEG', 'REP'], array_column($d['offer']->getGroups(), 'code'));
        $svc = (new \ReflectionClass(OfferService::class))->newInstanceWithoutConstructor();
        self::assertSame([], $svc->problemsToActivate($d['offer']));
    }

    public function testNegociacaoDeOfertaDePontaAPonta(): void
    {
        $s = $this->simular($this->demo(), 0);
        $items = $s['result']['items'];
        self::assertSame(25, \count($items));
        foreach ($items as $i) {
            self::assertEqualsWithDelta($i['volumeSuggested'], $i['volumeFinal'], 1e-9, $i['code']);
            self::assertTrue($i['discountPct'] >= 0 && $i['discountPct'] <= $i['maxDiscountPct'] + 1e-9, $i['code']);
            self::assertTrue($i['clientPrice'] < $i['listPriceAtDue'], $i['code']);
            self::assertTrue($i['offerPrice'] <= $i['clientPrice'] + 1e-9, $i['code']);
            self::assertTrue($i['offerPrice'] >= $i['capPrice'] - 1e-9, $i['code']);
            self::assertTrue($i['floorPrice'] <= $i['offerPrice'] + 1e-9 && $i['floorPrice'] >= $i['capPrice'] - 1e-9, $i['code']);
        }
        // Todos no objetivo → cada combo rende inteiro; desconto de cada item = seu máximo (somas ≥ teto do item).
        foreach ($items as $i) {
            self::assertEqualsWithDelta($i['maxDiscountPct'], $i['discountPct'], 1e-9, $i['code']);
        }
        // Negociado parte da lista; sem pendências para enviar.
        self::assertEqualsWithDelta($s['totals']['list'], $s['totals']['negotiated'], 1e-6);
        self::assertSame([], Negotiation::validate($s['lines'], '2027-04-30', '2026-11-30'));
        self::assertTrue($s['totals']['floor'] < $s['totals']['offer']);
    }

    public function testMenosShareMenosDesconto(): void
    {
        $d = $this->demo();
        $cheio = $this->simular($d, 0);
        $sementes = array_values(array_filter($cheio['result']['items'], static fn ($i) => $i['locomotive']));
        // Cliente não leva as sementes: os defensivos perdem a contribuição do grupo locomotiva.
        $s = $this->simular($d, 0, 'CONSULTOR', 'A_PRAZO', array_map(static fn ($i) => ['code' => $i['code'], 'volume' => 0], $sementes));
        $by = array_column($s['result']['items'], null, 'code');
        $byCheio = array_column($cheio['result']['items'], null, 'code');
        $menor = 0;
        foreach ($by as $code => $i) {
            self::assertTrue($i['discountPct'] <= $byCheio[$code]['discountPct'] + 1e-9, $code);
            $menor += $i['discountPct'] < $byCheio[$code]['discountPct'] - 1e-9 ? 1 : 0;
        }
        self::assertTrue($menor > 0);
        self::assertEqualsWithDelta(0.0, array_column($s['result']['groups'], null, 'code')['SEM']['progress'], 1e-12);
    }

    public function testHierarquiaEAVistaPorCelula(): void
    {
        $d = $this->demo();
        $c = $this->simular($d, 0, 'CONSULTOR');
        $g = $this->simular($d, 0, 'GERENTE');
        self::assertTrue($g['totals']['floor'] < $c['totals']['floor']);   // gerente alcança mais (cascata)
        self::assertEqualsWithDelta($c['totals']['offer'], $g['totals']['offer'], 1e-6);
        // À vista com 3% de benefício por célula: lista no vencimento 3 p.p. abaixo do a prazo.
        $av = $this->simular($d, 0, 'CONSULTOR', 'A_VISTA');
        $i = $av['result']['items'][0];
        $t = TimeValue::fractionUntil($av['ctx']['financial'], '2027-04-30');
        self::assertEqualsWithDelta((1 + $t - 0.03) / (1 + $t), $i['listPriceAtDue'] / $c['result']['items'][0]['listPriceAtDue'], 1e-9);
    }

    public function testConfiguracaoDaEmpresaValida(): void
    {
        $cfg = CompanySettings::defaults();
        self::assertSame([], $cfg->problems());
        self::assertSame(['CONSULTOR', 'GERENTE', 'DIRETOR'], $cfg->roleChain());
        self::assertSame(1, $cfg->roleLevel('GERENTE'));
        self::assertSame(-1, $cfg->roleLevel(null));
        $bad = $cfg->with(['roles' => [['code' => 'X'], ['code' => 'X']], 'autonomyMode' => 'OUTRO']);
        self::assertSame(2, \count($bad->problems()));
        $renomeada = $cfg->with(['roles' => [['code' => 'RTV', 'name' => 'RTV'], ['code' => 'GRV', 'name' => 'GRV', 'exceptionCapPct' => 4]]]);
        self::assertSame(['RTV', 'GRV'], $renomeada->roleChain());
        self::assertEqualsWithDelta(4.0, $renomeada->exceptionCapPct('GRV'), 1e-12);
        self::assertSame('C4', \App\Pricing\Engine\Segmentation::segmentFor(120, $cfg->segmentBands()));
        self::assertSame('VIP', \App\Pricing\Engine\Segmentation::segmentFor(50000, $cfg->segmentBands())); // SKAM é só manual
    }
}
