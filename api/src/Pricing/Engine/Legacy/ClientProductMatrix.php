<?php

namespace App\Pricing\Engine\Legacy;

use App\Pricing\Engine\PricingException;
use App\Pricing\Engine\TimeValue;

/**
 * Matriz cliente × produto (Fonte Geral!O:AC da planilha / "Configuração matriz cliente x produto"
 * no Odin). Chave = segmento do cliente + classe do produto ("C1 S", "VIP A"…).
 *
 * Percentuais na convenção da planilha: 15 = 15%.
 *
 * @phpstan-type MatrixEntry array{
 *   segment: string, productClass: string,
 *   maxAdjustmentPct: float, initialIndividualAdjustmentSharePct: float,
 *   maxCollectiveAdjustmentPct: float, collectiveOverPricePct: float,
 *   initialCollectiveAdjustmentSharePct: float,
 *   amiPct: array{DISTRIBUIDOR: float, RTV: float, GRV: float, DN: float},
 *   cashDiscountPct: float,
 *   roleAdditionalAdjustmentPct?: array{RTV?: float, GRV?: float, DN?: float, DISTRIBUIDOR?: float}
 * }
 * @phpstan-type UserProfile array{name: string, amiGroup: string, maxIndividualAdjustmentSharePct: float}
 */
final class ClientProductMatrix
{
    public const INDIVIDUAL = 'INDIVIDUAL';
    public const COLETIVO = 'COLETIVO';

    /** @var array<string, array<string, mixed>> */
    private array $byKey = [];

    /** @param list<array<string, mixed>> $entries */
    public function __construct(array $entries)
    {
        foreach ($entries as $e) {
            $this->byKey[self::key($e['segment'], $e['productClass'])] = $e;
        }
    }

    public static function key(string $segment, string $productClass): string
    {
        return $segment . ' ' . $productClass;
    }

    /**
     * TETO DO DESCONTO TOTAL (hipótese 2 da especificação v2, §4): o "ajuste máximo" da célula
     * segmento × classe limita quanto o preço pode cair abaixo da lista somando TODOS os descontos
     * (segmento, oferta e autonomia). Evidência: no Odin em produção o Verdavis de um cliente VIP
     * parou exatamente 10% abaixo da lista mesmo com o cliente acima do objetivo.
     *
     * @param array<string, mixed> $m
     */
    public static function totalDiscountCapPrice(float $listAtDue, array $m): float
    {
        return $listAtDue * (1 - (float) $m['maxAdjustmentPct'] / 100);
    }

    /**
     * Cadeia do ajuste adicional por papel (Odin V2): cada nível concede um % SOBRE o preço já
     * descontado pelo nível anterior. Distribuidor não está na cadeia comercial — só o próprio %.
     */
    public const ROLE_CHAIN = ['RTV', 'GRV', 'DN'];

    /**
     * Piso negociável do usuário = preço oferta × Π(1 − %adicional) dos papéis da cadeia até o dele.
     *
     * @param array<string, mixed> $m
     * @param array<string, mixed> $user
     */
    public static function roleFloor(float $offerPrice, array $m, array $user): float
    {
        $pcts = $m['roleAdditionalAdjustmentPct'] ?? [];
        if (!$pcts) {
            return $offerPrice;
        }
        $group = $user['amiGroup'];
        $chain = $group === 'DISTRIBUIDOR' ? ['DISTRIBUIDOR'] : array_slice(self::ROLE_CHAIN, 0, ((int) array_search($group, self::ROLE_CHAIN, true)) + 1);
        $price = $offerPrice;
        foreach ($chain as $role) {
            $price *= 1 - ((float) ($pcts[$role] ?? 0)) / 100;
        }
        return $price;
    }

    /** @return array<string, mixed> */
    public function get(string $segment, string $productClass): array
    {
        $k = self::key($segment, $productClass);
        if (!isset($this->byKey[$k])) {
            throw new PricingException(sprintf('Matriz sem linha para "%s"', $k));
        }
        return $this->byKey[$k];
    }

    /**
     * Hierarquia lista → cliente (colunas S..AB da aba Oferta). `$listAtDue` já no vencimento.
     *
     * - preço mínimo (S): individual = lista × (1 − AjMáx × share do perfil); coletivo = lista × (1 − AjMáx)
     * - preço cliente (T): lista × (1 − AjMáx × AjInicialIndividual)
     * - preço inicial coletivo (U): lista × (1 − AjMáx × AjInicialColetivo) / (1 − OverPrice)
     * - ajuste individual limitado ao AMI (truncado) do grupo do usuário; coletivo ao teto da matriz
     * - preço calculado (AB) = max(ajustado, mínimo)
     *
     * @param array<string, mixed> $m
     * @param array<string, mixed> $user
     * @return array{minPrice: float, clientPrice: float, initialCollectivePrice: float, amiPct: float,
     *               appliedIndividualAdjustmentPct: float, appliedCollectiveAdjustmentPct: float, calculatedUnitPrice: float}
     */
    public static function clientPrice(
        float $listAtDue,
        array $m,
        array $user,
        string $mode,
        float $requestedIndividualAdjustmentPct = 0.0,
        float $approvedCollectiveAdjustmentPct = 0.0,
    ): array {
        $maxAdj = (float) $m['maxAdjustmentPct'] / 100;

        $minPrice = $mode === self::INDIVIDUAL
            ? $listAtDue * (1 - $maxAdj * ((float) $user['maxIndividualAdjustmentSharePct'] / 100))
            : $listAtDue * (1 - $maxAdj);

        $client = $listAtDue * (1 - $maxAdj * ((float) $m['initialIndividualAdjustmentSharePct'] / 100));
        $initialCollective = ($listAtDue * (1 - $maxAdj * ((float) $m['initialCollectiveAdjustmentSharePct'] / 100)))
            / (1 - (float) $m['collectiveOverPricePct'] / 100);

        $ami = (float) (int) ((float) ($m['amiPct'][$user['amiGroup']] ?? 0));
        $appliedInd = min($requestedIndividualAdjustmentPct, $ami);
        $appliedCol = min($approvedCollectiveAdjustmentPct, (float) $m['maxCollectiveAdjustmentPct']);

        $adjusted = $mode === self::INDIVIDUAL
            ? $client * (1 - $appliedInd / 100)
            : $initialCollective * (1 - $appliedCol / 100);

        return [
            'minPrice' => $minPrice,
            'clientPrice' => $client,
            'initialCollectivePrice' => $initialCollective,
            'amiPct' => $ami,
            'appliedIndividualAdjustmentPct' => $appliedInd,
            'appliedCollectiveAdjustmentPct' => $appliedCol,
            'calculatedUnitPrice' => max($adjusted, $minPrice),
        ];
    }
}
