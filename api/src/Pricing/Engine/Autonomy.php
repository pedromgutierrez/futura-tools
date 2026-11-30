<?php

namespace App\Pricing\Engine;

/**
 * AUTONOMIA POR PAPEL + EXCEÇÃO APROVADA (spec v2 §7) — um único mecanismo que substitui o AMI da
 * planilha e o ajuste adicional por papel do Odin V2.
 *
 * % de cada papel = menor entre a célula da matriz e o limite da oferta (se a oferta definir).
 * Modo da empresa:
 *  - CASCATA: cada nível da hierarquia soma SOBRE o anterior, até o papel do usuário
 *             (Consultor 2%, Gerente 3% → o Gerente alcança 1 − 0,98 × 0,97 = 4,94%);
 *  - TETO:    cada papel tem o seu próprio limite total (só o % do papel do usuário vale).
 * Exceção aprovada pela alçada: % adicional abaixo do piso do consultor.
 *
 * O piso nunca fica abaixo do teto da matriz (hipótese 2) nem do preço mínimo do produto, e
 * nunca acima do próprio preço base. Restrição "sem autonomia adicional" da oferta zera tudo.
 */
final class Autonomy
{
    public const CASCATA = 'CASCATA';
    public const TETO = 'TETO';

    /**
     * % de autonomia efetivo do usuário (já composto, no modo cascata).
     *
     * @param array<string, mixed> $cell
     * @param array<string, mixed> $ctx {role, roleChain, autonomyMode}
     * @param array<string, mixed>|null $restrictions restrições da oferta
     */
    public static function effectivePct(array $cell, array $ctx, ?array $restrictions = null): float
    {
        if (!empty($restrictions['noExtraAutonomy'])) {
            return 0.0;
        }
        $role = $ctx['role'] ?? null;
        $chain = array_values($ctx['roleChain'] ?? []);
        $level = $role === null ? false : array_search($role, $chain, true);
        if ($level === false) {
            return 0.0;
        }
        $pct = static function (string $r) use ($cell, $restrictions): float {
            $p = (float) ($cell['roleAutonomyPct'][$r] ?? 0);
            if (isset($restrictions['roleAutonomyCapPct'][$r])) {
                $p = min($p, (float) $restrictions['roleAutonomyCapPct'][$r]);
            }
            return max(0.0, $p);
        };
        if (($ctx['autonomyMode'] ?? self::CASCATA) === self::TETO) {
            return $pct($role);
        }
        $factor = 1.0;
        foreach (\array_slice($chain, 0, $level + 1) as $r) {
            $factor *= 1 - $pct($r) / 100;
        }
        return 100 * (1 - $factor);
    }

    /**
     * Piso negociável de uma linha a partir do preço base (preço oferta; na VT, preço cliente).
     *
     * @param array<string, mixed> $cell
     * @param array<string, mixed> $ctx {role, roleChain, autonomyMode, exceptionPct?}
     * @param array<string, mixed>|null $restrictions
     * @return array{floorPrice: float, autonomyPct: float, exceptionPct: float, floorLimitedBy: string|null}
     */
    public static function floor(float $basePrice, array $cell, array $ctx, ?array $restrictions, ?float $capPrice, float $productFloorPrice = 0.0): array
    {
        $autonomy = self::effectivePct($cell, $ctx, $restrictions);
        $exception = empty($restrictions['noExtraAutonomy']) ? max(0.0, (float) ($ctx['exceptionPct'] ?? 0)) : 0.0;
        $floor = $basePrice * (1 - $autonomy / 100) * (1 - $exception / 100);
        $limitedBy = null;
        if ($capPrice !== null && $floor < $capPrice) {
            $floor = $capPrice;
            $limitedBy = 'TETO_MATRIZ';
        }
        if ($productFloorPrice > 0 && $floor < $productFloorPrice) {
            $floor = $productFloorPrice;
            $limitedBy = 'PISO_PRODUTO';
        }
        if ($floor > $basePrice) {
            $floor = $basePrice;
        }
        return ['floorPrice' => $floor, 'autonomyPct' => $autonomy, 'exceptionPct' => $exception, 'floorLimitedBy' => $limitedBy];
    }
}
