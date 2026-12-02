<?php

namespace App\Pricing\Engine;

/**
 * Segmentação do cliente a partir do CRM (Rodrigo — CRM TSA/1994; treinamento Odin):
 * índice = Σ área plantada da cultura × peso da cultura (soja = 1,00).
 * Ex.: 1 ha de soja = 1 ponto; 1 ha de milho safrinha = 0,57; 1 ha de tomate = 20.
 * O segmento é a faixa em que o índice cai. Sem área por cultura na safra, o cliente
 * não é segmentado — a regra do Odin ("não aparece nem é segmentado").
 */
final class Segmentation
{
    /** Faixas do slide "Pilares | Clientes" (configuráveis por tenant). @var list<array{segment: string, min: float}> */
    public const DEFAULT_BANDS = [
        ['segment' => 'C4', 'min' => 0],
        ['segment' => 'C3', 'min' => 500],
        ['segment' => 'C2', 'min' => 1000],
        ['segment' => 'C1', 'min' => 2000],
        ['segment' => 'VIP', 'min' => 3000],
    ];

    /**
     * @param array<string, float> $areaByCulture
     * @param array<string, float> $weightByCulture
     */
    public static function index(array $areaByCulture, array $weightByCulture): float
    {
        $idx = 0.0;
        foreach ($areaByCulture as $culture => $area) {
            if (!array_key_exists($culture, $weightByCulture)) {
                throw new PricingException("Cultura sem peso de segmentação: {$culture}");
            }
            $idx += $area * $weightByCulture[$culture];
        }
        return $idx;
    }

    /**
     * Índice por VOLUME (Futura Tintas): volume comprado em 12 meses, na unidade da empresa (galões).
     * Com menos de 12 meses de histórico, anualiza: volume × 12 ÷ meses observados.
     */
    public static function volumeIndex(float $volume, int $monthsObserved = 12): float
    {
        if ($monthsObserved <= 0) {
            throw new PricingException('Período de histórico de volume inválido.');
        }
        return max(0.0, $volume) * 12 / $monthsObserved;
    }

    /** @param list<array{segment: string, min: float|int}> $bands */
    public static function segmentFor(float $index, array $bands = self::DEFAULT_BANDS): string
    {
        usort($bands, static fn ($a, $b) => $b['min'] <=> $a['min']);
        foreach ($bands as $b) {
            if ($index >= $b['min']) {
                return $b['segment'];
            }
        }
        return end($bands)['segment'];
    }
}
