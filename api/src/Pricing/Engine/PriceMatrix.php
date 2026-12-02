<?php

namespace App\Pricing\Engine;

/**
 * Matriz cliente × produto do motor v2 (spec v2 §4) e a hierarquia de preço até o preço cliente.
 *
 *   preço de lista (data-base)
 *     × (1 + tempo − benefício à vista)      = LISTA NO VENCIMENTO   (tempo: juros > 0, antecipação < 0)
 *     × (1 − ajuste de partida da célula)    = PREÇO CLIENTE
 *   teto (hipótese 2): lista no vencimento × (1 − ajuste máximo) é o menor preço possível.
 *
 * Célula: {segment, productClass, channel|null, startAdjustmentPct, maxAdjustmentPct,
 *          roleAutonomyPct: {papel: %}, cashBenefitPct}. Percentuais: 15 = 15%.
 */
final class PriceMatrix
{
    /** @var array<string, array<string, mixed>> */
    private array $cells = [];

    /** @param list<array<string, mixed>> $cells */
    public function __construct(array $cells)
    {
        foreach ($cells as $c) {
            $this->cells[self::key($c['segment'], $c['productClass'], $c['channel'] ?? null)] = $c;
        }
    }

    public static function key(string $segment, string $productClass, ?string $channel): string
    {
        return $segment . '|' . $productClass . '|' . ($channel ?? '*');
    }

    /** Célula do canal, se houver; senão a célula que vale para todos os canais. @return array<string, mixed> */
    public function get(string $segment, string $productClass, ?string $channel = null): array
    {
        $c = ($channel !== null ? ($this->cells[self::key($segment, $productClass, $channel)] ?? null) : null)
            ?? $this->cells[self::key($segment, $productClass, null)] ?? null;
        if ($c === null) {
            throw new PricingException(sprintf('Matriz sem célula para o segmento %s × classe %s%s.', $segment, $productClass, $channel ? " (canal {$channel})" : ''));
        }
        return $c;
    }

    /**
     * Benefício à vista em % (spec v2 §8): só na modalidade à vista e conforme o modo da empresa
     * (DESLIGADO · FIXO_SAFRA · POR_CELULA).
     *
     * @param array<string, mixed> $cell
     * @param array<string, mixed> $ctx
     */
    public static function cashBenefitPct(array $cell, array $ctx): float
    {
        if (($ctx['payment'] ?? '') !== TimeValue::A_VISTA) {
            return 0.0;
        }
        return match ($ctx['cashBenefitMode'] ?? 'DESLIGADO') {
            'FIXO_SAFRA' => (float) ($ctx['cashBenefitSeasonPct'] ?? 0),
            'POR_CELULA' => (float) ($cell['cashBenefitPct'] ?? 0),
            default => 0.0,
        };
    }

    /**
     * Preços de um produto para o cliente: lista no vencimento, preço cliente e teto da matriz.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $cell
     * @param array<string, mixed> $ctx
     * @return array{listPriceAtBase: float, listPriceAtDue: float, cashBenefitPct: float, clientPrice: float, capPrice: float|null, productFloorPrice: float}
     */
    public static function prices(array $product, array $cell, array $ctx, float $timeFraction): array
    {
        // Índice de preço do perfil do cliente (Futura: tipo de loja × porte × região); 1 = lista pura.
        $base = (float) $product['listPrice'] * (float) ($ctx['listPriceFactor'] ?? 1.0);
        $cash = self::cashBenefitPct($cell, $ctx);
        $list = $base * (1 + $timeFraction - $cash / 100);
        $client = $list * (1 - (float) $cell['startAdjustmentPct'] / 100);
        $cap = !empty($ctx['capTotalDiscountAtMatrixMax']) ? $list * (1 - (float) $cell['maxAdjustmentPct'] / 100) : null;
        if ($cap !== null && $client < $cap) {
            $client = $cap; // ajuste de partida acima do máximo: a célula está inconsistente, vale o teto
        }
        return [
            'listPriceAtBase' => $base,
            'listPriceAtDue' => $list,
            'cashBenefitPct' => $cash,
            'clientPrice' => $client,
            'capPrice' => $cap,
            'productFloorPrice' => (float) ($product['floorPrice'] ?? 0),
        ];
    }
}
