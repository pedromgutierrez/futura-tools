<?php

namespace App\Tests\Pricing\Legacy;

use App\Pricing\Engine\Legacy\OfferEngine;
use PHPUnit\Framework\TestCase;

/**
 * PARIDADE com a planilha original "Oferta SinAgro Soja_24_25_infos.xlsm".
 *
 * A fixture foi gerada recalculando a .xlsm no LibreOffice em 7 cenários (base · volumes abaixo
 * do objetivo · catalisadores cruzados, inclusive slot vazio e total de fase · individual C3/RTV
 * com AMI · a prazo com 10,6% de juros · à vista VIP · coletivo aprovado 3%). Entradas e saídas
 * vêm do MESMO recálculo; o motor tem que reproduzir cada célula. Regerar: tools/odin-parity/.
 *
 * Se este teste quebrar, o motor deixou de ser a planilha — e isso só pode acontecer por decisão
 * explícita de regra (docs/historico/ESPECIFICACAO-v0.1.md §7), nunca por acidente.
 */
final class ParidadePlanilhaOdinTest extends TestCase
{
    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function cenarios(): iterable
    {
        $fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/odin-planilha.json'), true);
        foreach ($fx as $f) {
            yield $f['name'] => [$f];
        }
    }

    /**
     * @dataProvider cenarios
     * @param array<string, mixed> $fx
     */
    public function testMotorReproduzAPlanilhaCelulaACelula(array $fx): void
    {
        $r = OfferEngine::price($fx['input']);
        $bySlot = array_column($r['items'], null, 'slot');
        $byPhase = array_column($r['phaseTotals'], null, 'phase');

        self::assertEqualsWithDelta($fx['expected']['interestPct'], ($r['interestFactor'] - 1) * 100, 1e-9, 'juros do período');

        $conferidos = 0;
        foreach ($fx['expected']['items'] as $slot => $esperado) {
            if (str_starts_with($slot, 'Total F')) {
                $ph = (int) substr($slot, 7);
                $this->confere($esperado['msDeviationPts'], $byPhase[$ph]['msDeviationPts'], "$slot.msDeviationPts");
                $conferidos++;
                continue;
            }
            foreach ($esperado as $campo => $v) {
                $this->confere($v, $bySlot[$slot][$campo], "$slot.$campo");
                $conferidos++;
            }
        }
        self::assertGreaterThan(1000, $conferidos);
        $this->confere($fx['expected']['totalWithoutOffer'], $r['totalWithoutOffer'], 'totalWithoutOffer');
        $this->confere($fx['expected']['totalWithOffer'], $r['totalWithOffer'], 'totalWithOffer');
    }

    private function confere(float $esperado, float $obtido, string $rotulo): void
    {
        self::assertEqualsWithDelta($esperado, $obtido, max(1e-6, abs($esperado) * 1e-9), $rotulo);
    }
}
