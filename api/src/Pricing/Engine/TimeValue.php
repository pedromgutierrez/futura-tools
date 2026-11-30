<?php

namespace App\Pricing\Engine;

/**
 * Valor do dinheiro no tempo — regra da planilha Odin (Info Negociacao!I17/H17 e Oferta!R).
 *
 * O PREÇO É UMA FUNÇÃO DO TEMPO, antes e depois da data de início de cobrança de juros (decisão
 * do Rodrigo, 04/11/2026):
 *  - vencimento DEPOIS do início de cobrança → JUROS: meses = dias/30 × taxa mensal (simples);
 *  - vencimento ANTES → ANTECIPAÇÃO (não é "desconto"): o mesmo cálculo com sinal negativo, à taxa
 *    de antecipação (`monthlyAnticipationPct`; se ausente, a própria taxa de juros).
 * À vista não tem juros nem antecipação e ganha o %Cash da matriz.
 *
 * A planilha original zerava a antecipação; isso ainda pode ser ligado por condição financeira
 * com `applyAnticipation = false` (legado).
 */
final class TimeValue
{
    public const A_VISTA = 'A_VISTA';
    public const A_PRAZO = 'A_PRAZO';

    public static function daysBetween(string $from, string $to): int
    {
        $a = new \DateTimeImmutable($from . ' 00:00:00', new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to . ' 00:00:00', new \DateTimeZone('UTC'));
        return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }

    /**
     * Juros do período como fração (0.045 = 4,5%).
     *
     * Fração positiva = juros; negativa = antecipação.
     *
     * @param array{monthlyInterestPct: float|int, interestStartDate: string, cultureDaysOffset?: float|int,
     *              applyAnticipation?: bool, monthlyAnticipationPct?: float|int|null} $financial
     */
    public static function interestFraction(array $financial, string $dueDate, string $payment): float
    {
        if ($payment === self::A_VISTA) {
            return 0.0;
        }
        $months = (self::daysBetween($financial['interestStartDate'], $dueDate) + (float) ($financial['cultureDaysOffset'] ?? 0)) / 30;
        if ($months >= 0) {
            return $months * ((float) $financial['monthlyInterestPct'] / 100);
        }
        if (!($financial['applyAnticipation'] ?? true)) {
            return 0.0;
        }
        $rate = $financial['monthlyAnticipationPct'] ?? $financial['monthlyInterestPct'];
        return $months * ((float) $rate / 100);
    }

    /**
     * Motor v2: fração de tempo entre o início de cobrança e a data (vencimento ou, à vista, a data
     * do pagamento). Positiva = juros; negativa = antecipação. Não depende da modalidade — o
     * benefício à vista é um componente à parte (§8 da spec v2), somado depois.
     *
     * @param array<string, mixed> $financial
     */
    public static function fractionUntil(array $financial, string $date): float
    {
        return self::interestFraction($financial, $date, self::A_PRAZO);
    }

    /** Rótulo do componente de tempo para a tela. */
    public static function label(float $fraction): string
    {
        return $fraction < 0 ? 'antecipação' : 'juros';
    }

    /** Preço de lista no vencimento ("Preço Ponta a Prazo"). */
    public static function listPriceAtDue(float $listPriceAtBase, float $interest, string $payment, float $cashDiscountPct): float
    {
        $withInterest = $listPriceAtBase * (1 + $interest);
        return $payment === self::A_VISTA ? $withInterest * (1 - $cashDiscountPct / 100) : $withInterest;
    }

    /**
     * Traz um preço do vencimento para a data-base (margem gerencial). Juros a partir do início de
     * cobrança NÃO são margem — por isso a margem é sempre medida na data-base (decisão do Rodrigo).
     */
    public static function priceAtBase(float $priceAtDue, float $interest): float
    {
        return $priceAtDue / (1 + $interest);
    }
}
