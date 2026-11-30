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
