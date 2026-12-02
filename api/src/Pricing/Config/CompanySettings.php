<?php

namespace App\Pricing\Config;

/**
 * Configuração de precificação de UMA empresa do hub (especificação v2 §2).
 *
 * Tudo nasce com o PADRÃO SUGERIDO (taxonomia do Odin) e pode ser renomeado, criado ou removido
 * pela empresa: segmentos de cliente, classes de produto, hierarquia comercial (cadeia de alçada),
 * canais de venda, modo de autonomia, benefício à vista e teto do ajuste máximo.
 *
 * Fica num único JSON na Company: é lida em toda simulação e muda raramente.
 */
final class CompanySettings
{
    public const AUTONOMIA_CASCATA = 'CASCATA';
    public const AUTONOMIA_TETO = 'TETO';

    public const AVISTA_DESLIGADO = 'DESLIGADO';
    public const AVISTA_FIXO_SAFRA = 'FIXO_SAFRA';
    public const AVISTA_POR_CELULA = 'POR_CELULA';

    /** Padrão sugerido (Odin). */
    public const DEFAULTS = [
        // Faixas de índice de área ponderada. minIndex nulo = segmento só manual (key account).
        'clientSegments' => [
            ['code' => 'C4', 'name' => 'C4', 'minIndex' => 0],
            ['code' => 'C3', 'name' => 'C3', 'minIndex' => 500],
            ['code' => 'C2', 'name' => 'C2', 'minIndex' => 1000],
            ['code' => 'C1', 'name' => 'C1', 'minIndex' => 2000],
            ['code' => 'VIP', 'name' => 'VIP', 'minIndex' => 3000],
            ['code' => 'SKAM', 'name' => 'SKAM (key account)', 'minIndex' => null],
        ],
        // Peso da cultura no índice (soja = 1,00).
        'cultureWeights' => ['Soja' => 1.0, 'Milho' => 1.0, 'Milho Safrinha' => 0.57, 'Algodão' => 2.0, 'Tomate' => 20.0],
        'productClasses' => [
            ['code' => 'A', 'name' => 'A', 'referenceMarginPct' => 30],
            ['code' => 'B', 'name' => 'B', 'referenceMarginPct' => 20],
            ['code' => 'C', 'name' => 'C', 'referenceMarginPct' => 18],
            ['code' => 'D', 'name' => 'D', 'referenceMarginPct' => 15],
            ['code' => 'S', 'name' => 'S', 'referenceMarginPct' => 12],
            ['code' => 'F', 'name' => 'F', 'referenceMarginPct' => 7],
        ],
        // Hierarquia comercial, do nível mais baixo ao mais alto (= cadeia de alçada).
        // exceptionCapPct: até quanto o papel aprova de exceção (ajuste coletivo) para quem está abaixo.
        'roles' => [
            ['code' => 'CONSULTOR', 'name' => 'Consultor', 'exceptionCapPct' => 0],
            ['code' => 'GERENTE', 'name' => 'Gerente', 'exceptionCapPct' => 3],
            ['code' => 'DIRETOR', 'name' => 'Diretor', 'exceptionCapPct' => 6],
        ],
        'channels' => [
            ['code' => 'DIRETA', 'name' => 'Venda direta'],
            ['code' => 'DISTRIBUIDOR', 'name' => 'Distribuidor'],
            ['code' => 'REVENDA', 'name' => 'Revenda'],
        ],
        'portfolioSegments' => ['SEMENTES', 'FERTILIZANTES', 'DEFENSIVOS', 'ESPECIALIDADES'],
        'autonomyMode' => self::AUTONOMIA_CASCATA,
        'cashBenefit' => ['mode' => self::AVISTA_DESLIGADO, 'pctBySeason' => []],
        // Hipótese 2: o ajuste máximo da célula é teto do desconto total sobre a lista.
        'capTotalDiscountAtMatrixMax' => true,
        // ── Generalização para fora do agro (Futura Tintas) ──────────────────────────────────
        // Base do índice de segmentação: AREA = Σ área × peso da cultura (Odin);
        // VOLUME = volume comprado nos últimos 12 meses, na unidade da empresa (galões na Futura).
        'segmentationBasis' => self::SEGMENTACAO_AREA,
        // Negociação exige cultura? No agro sim (uma cultura por negociação); em tintas não existe.
        'requireCulture' => true,
        // Nome do período comercial na tela ("Safra" no agro; "Período" na Futura).
        'periodLabel' => 'Safra',
        // Previsão mínima de entrega (dias) por segmento de portfólio; ausente = 1 dia.
        'minDeliveryDays' => ['FERTILIZANTES' => 20, 'SEMENTES' => 15, 'DEFENSIVOS' => 1, 'ESPECIALIDADES' => 1],
        // ── Preço e margem da Futura (artifact "Novos clientes"); no agro ficam desligados ─────
        // Imposto sobre a receita descontado antes da margem (PIS/COFINS 9,25% na Futura).
        'netRevenueTaxPct' => 0.0,
        // Fator do preço sem ICMS → com ICMS, por UF do cliente (só exibição; o motor trabalha sem ICMS).
        'icmsFactorByUf' => [],
        'icmsFactorDefault' => 1.0,
        // Margem de contribuição do PEDIDO sobre a receita líquida: mínima e ideal (%). Nulo = sem regra.
        'orderMargin' => null,
        // Índice do preço de lista por perfil do cliente: chave tipo de loja (T|M) + porte (1..3) + região.
        // É o "desconto por tamanho que já damos hoje" (1,000 = preço de referência).
        'priceIndex' => [],
        'regionByUf' => [],
        // Produtos com desconto livre até X%, pago pelo resto do pedido (massa corrida na Futura): o
        // piso da linha não é a autonomia do papel, e sim a margem do pedido.
        'freeDiscountProducts' => [],
        // Itens provisórios já confirmados pela Futura (aba Dados): chave => {by, at}.
        'confirmations' => [],
    ];

    public const SEGMENTACAO_AREA = 'AREA';
    public const SEGMENTACAO_VOLUME = 'VOLUME';

    /**
     * Preset da FUTURA TINTAS (indústria de tintas imobiliárias que vende para revendas).
     * Hipóteses iniciais tiradas da base de vendas jan–ago/2026 — tudo [confirmar com a Futura]:
     *  - segmentos por galões/ano (anualizado): mediana ≈ 2,9 mil, p90 ≈ 22,5 mil;
     *  - classes = posicionamento da linha (as margens de referência ficam em branco até termos custo);
     *  - hierarquia = negociador (representante) → supervisor → gerente → diretor.
     */
    public const PRESET_FUTURA = [
        'clientSegments' => [
            ['code' => 'BRONZE', 'name' => 'Bronze', 'minIndex' => 0],
            ['code' => 'PRATA', 'name' => 'Prata', 'minIndex' => 1000],
            ['code' => 'OURO', 'name' => 'Ouro', 'minIndex' => 5000],
            ['code' => 'DIAMANTE', 'name' => 'Diamante', 'minIndex' => 15000],
            ['code' => 'PLATINA', 'name' => 'Platina', 'minIndex' => 40000],
            ['code' => 'KEY', 'name' => 'Key account', 'minIndex' => null],
        ],
        'cultureWeights' => [],
        'productClasses' => [
            ['code' => 'PREMIUM', 'name' => 'Premium', 'referenceMarginPct' => null],
            ['code' => 'STANDARD', 'name' => 'Standard', 'referenceMarginPct' => null],
            ['code' => 'ECONOMICA', 'name' => 'Econômica', 'referenceMarginPct' => null],
            ['code' => 'COMPLEMENTO', 'name' => 'Complementos (massas, seladores, fundos)', 'referenceMarginPct' => null],
            ['code' => 'ESPECIAL', 'name' => 'Especialidades (piso, texturas, esmaltes, vernizes)', 'referenceMarginPct' => null],
        ],
        'roles' => [
            ['code' => 'NEGOCIADOR', 'name' => 'Negociador', 'exceptionCapPct' => 0],
            ['code' => 'SUPERVISOR', 'name' => 'Supervisor', 'exceptionCapPct' => 2],
            ['code' => 'GERENTE', 'name' => 'Gerente comercial', 'exceptionCapPct' => 4],
            ['code' => 'DIRETOR', 'name' => 'Diretor', 'exceptionCapPct' => 8],
        ],
        'channels' => [
            ['code' => 'REVENDA', 'name' => 'Revenda de tintas / material de construção'],
            ['code' => 'DISTRIBUIDOR', 'name' => 'Distribuidor'],
            ['code' => 'CONSTRUTORA', 'name' => 'Construtora / obra'],
        ],
        'portfolioSegments' => ['TINTAS', 'COMPLEMENTOS', 'TEXTURAS', 'ESMALTES', 'ESPECIALIDADES'],
        'autonomyMode' => self::AUTONOMIA_CASCATA,
        'cashBenefit' => ['mode' => self::AVISTA_FIXO_SAFRA, 'pctBySeason' => []],
        'capTotalDiscountAtMatrixMax' => true,
        'segmentationBasis' => self::SEGMENTACAO_VOLUME,
        'requireCulture' => false,
        'periodLabel' => 'Período',
        'minDeliveryDays' => [],
        // Do artifact "Novos clientes" (simulador de pedido) — o seed substitui pelos valores extraídos.
        'netRevenueTaxPct' => 9.25,
        'icmsFactorByUf' => [],
        'icmsFactorDefault' => 1.075,
        'orderMargin' => ['minPct' => 25.0, 'idealPct' => 30.0],
        'priceIndex' => [],
        'regionByUf' => [
            'RO' => 'N', 'AC' => 'N', 'AM' => 'N', 'RR' => 'N', 'PA' => 'N', 'AP' => 'N', 'TO' => 'N',
            'MA' => 'NE', 'PI' => 'NE', 'CE' => 'NE', 'RN' => 'NE', 'PB' => 'NE', 'PE' => 'NE', 'AL' => 'NE', 'SE' => 'NE', 'BA' => 'NE',
            'MG' => 'SE', 'ES' => 'SE', 'RJ' => 'SE', 'SP' => 'SE', 'PR' => 'S', 'SC' => 'S', 'RS' => 'S',
            'MS' => 'CO', 'MT' => 'CO', 'GO' => 'CO', 'DF' => 'CO',
        ],
        'freeDiscountProducts' => ['302BL' => 50.0],
    ];

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    /** @param array<string, mixed>|null $stored */
    public static function fromArray(?array $stored): self
    {
        $d = self::DEFAULTS;
        foreach ((array) $stored as $k => $v) {
            if (array_key_exists($k, $d)) {
                $d[$k] = $v;
            }
        }
        $d['cashBenefit'] = ((array) $d['cashBenefit']) + self::DEFAULTS['cashBenefit'];
        return new self($d);
    }

    public static function defaults(): self
    {
        return new self(self::DEFAULTS);
    }

    /** Configuração inicial da Futura Tintas (ver PRESET_FUTURA). */
    public static function futura(): self
    {
        return self::fromArray(self::PRESET_FUTURA);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Aplica uma alteração parcial (tela de configuração) e devolve a nova configuração.
     *
     * @param array<string, mixed> $patch
     */
    public function with(array $patch): self
    {
        return self::fromArray(array_replace($this->data, array_intersect_key($patch, self::DEFAULTS)));
    }

    /** @return list<string> problemas que impedem salvar */
    public function problems(): array
    {
        $p = [];
        foreach (['clientSegments' => 'segmento', 'productClasses' => 'classe', 'roles' => 'papel', 'channels' => 'canal'] as $k => $label) {
            $codes = array_map(static fn ($x) => trim((string) ($x['code'] ?? '')), $this->data[$k]);
            if (!$codes) {
                $p[] = "Cadastre ao menos um {$label}.";
            }
            if (\in_array('', $codes, true)) {
                $p[] = "Todo {$label} precisa de código.";
            }
            if (\count($codes) !== \count(array_unique($codes))) {
                $p[] = "Código de {$label} repetido.";
            }
        }
        if (!\in_array($this->data['autonomyMode'], [self::AUTONOMIA_CASCATA, self::AUTONOMIA_TETO], true)) {
            $p[] = 'Modo de autonomia inválido (CASCATA ou TETO).';
        }
        if (!\in_array($this->data['cashBenefit']['mode'], [self::AVISTA_DESLIGADO, self::AVISTA_FIXO_SAFRA, self::AVISTA_POR_CELULA], true)) {
            $p[] = 'Modo do benefício à vista inválido.';
        }
        foreach ($this->data['roles'] as $r) {
            if ((float) ($r['exceptionCapPct'] ?? 0) < 0) {
                $p[] = "Teto de exceção negativo no papel {$r['code']}.";
            }
        }
        foreach ($this->data['cultureWeights'] as $c => $w) {
            if (!is_numeric($w) || $w < 0) {
                $p[] = "Peso inválido para a cultura {$c}.";
            }
        }
        if (!\in_array($this->data['segmentationBasis'], [self::SEGMENTACAO_AREA, self::SEGMENTACAO_VOLUME], true)) {
            $p[] = 'Base de segmentação inválida (AREA ou VOLUME).';
        }
        if ($this->data['segmentationBasis'] === self::SEGMENTACAO_AREA && !$this->data['cultureWeights']) {
            $p[] = 'Segmentação por área exige o peso de ao menos uma cultura.';
        }
        $tax = $this->data['netRevenueTaxPct'];
        if (!is_numeric($tax) || $tax < 0 || $tax >= 100) {
            $p[] = 'Imposto sobre a receita inválido (0 a 100%).';
        }
        $om = $this->data['orderMargin'];
        if ($om !== null && (!is_numeric($om['minPct'] ?? null) || !is_numeric($om['idealPct'] ?? null) || $om['idealPct'] < $om['minPct'])) {
            $p[] = 'Margem do pedido inválida: informe mínima e ideal (ideal ≥ mínima).';
        }
        foreach ((array) $this->data['priceIndex'] as $k => $v) {
            if (!is_numeric($v) || $v <= 0) {
                $p[] = "Índice de preço inválido em {$k}.";
            }
        }
        foreach ((array) $this->data['freeDiscountProducts'] as $code => $v) {
            if (!is_numeric($v) || $v < 0 || $v > 100) {
                $p[] = "Desconto livre inválido para {$code}.";
            }
        }
        foreach ((array) $this->data['minDeliveryDays'] as $seg => $d) {
            if (!is_numeric($d) || $d < 0) {
                $p[] = "Prazo mínimo de entrega inválido para {$seg}.";
            }
        }
        return $p;
    }

    /** @return list<string> */
    public function segmentCodes(): array { return array_column($this->data['clientSegments'], 'code'); }
    /** @return list<string> */
    public function classCodes(): array { return array_column($this->data['productClasses'], 'code'); }
    /** @return list<string> */
    public function channelCodes(): array { return array_column($this->data['channels'], 'code'); }
    /** Papéis do mais baixo ao mais alto. @return list<string> */
    public function roleChain(): array { return array_column($this->data['roles'], 'code'); }
    public function autonomyMode(): string { return $this->data['autonomyMode']; }
    public function capTotalDiscountAtMatrixMax(): bool { return (bool) $this->data['capTotalDiscountAtMatrixMax']; }
    public function cashBenefitMode(): string { return $this->data['cashBenefit']['mode']; }
    /** @return array<string, float> */
    public function cultureWeights(): array { return array_map('floatval', $this->data['cultureWeights']); }

    public function segmentationBasis(): string { return $this->data['segmentationBasis']; }
    public function requiresCulture(): bool { return (bool) $this->data['requireCulture']; }
    public function periodLabel(): string { return (string) $this->data['periodLabel']; }
    /** @return list<string> */
    public function portfolioSegments(): array { return array_values((array) $this->data['portfolioSegments']); }
    public function minDeliveryDays(?string $portfolioSegment): int
    {
        return (int) ($this->data['minDeliveryDays'][$portfolioSegment ?? ''] ?? 1);
    }

    public function netRevenueTaxPct(): float { return (float) $this->data['netRevenueTaxPct']; }

    public function icmsFactor(?string $uf): float
    {
        return (float) ($this->data['icmsFactorByUf'][$uf ?? ''] ?? $this->data['icmsFactorDefault']);
    }

    /** @return array{minPct: float, idealPct: float}|null */
    public function orderMargin(): ?array
    {
        $om = $this->data['orderMargin'];
        return $om === null ? null : ['minPct' => (float) $om['minPct'], 'idealPct' => (float) $om['idealPct']];
    }

    public function regionOf(?string $uf): ?string { return $this->data['regionByUf'][$uf ?? ''] ?? null; }

    /**
     * Índice do preço de lista para o perfil do cliente (tipo de loja, porte, UF). Sem perfil ou sem
     * índice para a combinação: 1,0 (preço de referência) e `matched = false`.
     *
     * @return array{factor: float, key: string|null, matched: bool}
     */
    public function priceIndexFor(?string $storeType, ?int $porte, ?string $uf): array
    {
        $region = $this->regionOf($uf);
        if (!$storeType || !$porte || !$region) {
            return ['factor' => 1.0, 'key' => null, 'matched' => false];
        }
        $key = $storeType . $porte . $region;
        $f = $this->data['priceIndex'][$key] ?? null;
        return $f === null ? ['factor' => 1.0, 'key' => $key, 'matched' => false] : ['factor' => (float) $f, 'key' => $key, 'matched' => true];
    }

    public function freeDiscountPct(?string $productCode): ?float
    {
        $v = $this->data['freeDiscountProducts'][$productCode ?? ''] ?? null;
        return $v === null ? null : (float) $v;
    }

    public function hasRole(string $code): bool { return \in_array($code, $this->roleChain(), true); }

    /** Posição do papel na cadeia (0 = mais baixo); −1 se não existe. */
    public function roleLevel(?string $code): int
    {
        $i = $code === null ? false : array_search($code, $this->roleChain(), true);
        return $i === false ? -1 : (int) $i;
    }

    public function roleName(?string $code): ?string
    {
        foreach ($this->data['roles'] as $r) {
            if ($r['code'] === $code) {
                return $r['name'] ?? $code;
            }
        }
        return $code;
    }

    public function exceptionCapPct(?string $role): float
    {
        foreach ($this->data['roles'] as $r) {
            if ($r['code'] === $role) {
                return (float) ($r['exceptionCapPct'] ?? 0);
            }
        }
        return 0.0;
    }

    /** % fixo do benefício à vista da safra (modo FIXO_SAFRA). */
    public function cashBenefitPctForSeason(string $season): float
    {
        return (float) ($this->data['cashBenefit']['pctBySeason'][$season] ?? 0);
    }

    /** Faixas automáticas de segmentação (sem os segmentos só manuais). @return list<array{segment: string, min: float}> */
    public function segmentBands(): array
    {
        $bands = [];
        foreach ($this->data['clientSegments'] as $s) {
            if (isset($s['minIndex']) && $s['minIndex'] !== '' && $s['minIndex'] !== null) {
                $bands[] = ['segment' => $s['code'], 'min' => (float) $s['minIndex']];
            }
        }
        return $bands;
    }
}
