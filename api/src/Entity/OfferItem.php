<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Item de uma oferta estruturada (spec v2 §5.1). `code` identifica o item dentro da oferta
 * ("I1", "I2"…) e é por ele que grupos e combos se referem.
 *
 * MS% (share de mercado do cliente no item):
 *  - `msOfferPct`     MS% Oferta — mínimo obrigatório para levar a oferta (volume mínimo);
 *  - `msTriggerPct`   MS% Gatilho — a partir dele o item começa a render desconto como catalisador;
 *  - `msObjectivePct` MS% Objetivo — no objetivo o catalisador rende o desconto do combo inteiro;
 *  - `msMaxPct`       MS% Máximo — teto de volume.
 *
 * `combos`: [{type: ITEM|GRUPO, ref: código, discountPct}] — o que catalisa o desconto DESTE item.
 * O item pode ser catalisador de si mesmo (type ITEM, ref = o próprio código).
 * `maxDiscountPct`: teto do desconto do item (soma das contribuições).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_offer_item_code', columns: ['offer_id', 'code'])]
class OfferItem
{
    public const COMBO_ITEM = 'ITEM';
    public const COMBO_GRUPO = 'GRUPO';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Offer $offer = null;

    #[ORM\Column(length: 16)]
    private ?string $code = null;

    #[ORM\Column(type: 'smallint')]
    private int $sortOrder = 0;

    #[ORM\ManyToOne]
    private ?Product $product = null;

    /** Produto locomotiva = puxador do ajuste (informativo na tela). */
    #[ORM\Column]
    private bool $locomotive = false;

    #[ORM\Column(type: 'float')] private float $adoptionPct = 100.0;
    #[ORM\Column(type: 'float')] private float $usePct = 100.0;
    #[ORM\Column(type: 'float')] private float $dose = 0.0;
    #[ORM\Column(type: 'float')] private float $msOfferPct = 0.0;
    #[ORM\Column(type: 'float')] private float $msTriggerPct = 0.0;
    #[ORM\Column(type: 'float')] private float $msObjectivePct = 0.0;
    #[ORM\Column(type: 'float')] private float $msMaxPct = 100.0;
    #[ORM\Column(type: 'float')] private float $maxDiscountPct = 0.0;

    #[ORM\Column(type: Types::JSON)]
    private array $combos = [];

    /** Formato de item do motor (OfferPricing). */
    public function toEngine(): array
    {
        return [
            'code' => $this->code,
            'productId' => $this->product ? (string) $this->product->getId() : null,
            'locomotive' => $this->locomotive,
            'adoptionPct' => $this->adoptionPct,
            'usePct' => $this->usePct,
            'dose' => $this->dose,
            'msOfferPct' => $this->msOfferPct,
            'msTriggerPct' => $this->msTriggerPct,
            'msObjectivePct' => $this->msObjectivePct,
            'msMaxPct' => $this->msMaxPct,
            'maxDiscountPct' => $this->maxDiscountPct,
            'combos' => $this->combos,
        ];
    }

    /** Aplica os parâmetros vindos da API/importação (formato do motor). */
    public function applyValues(array $v): static
    {
        $this->code = (string) $v['code'];
        $this->locomotive = (bool) ($v['locomotive'] ?? false);
        foreach (['adoptionPct' => 100, 'usePct' => 100, 'dose' => 0, 'msOfferPct' => 0, 'msTriggerPct' => 0,
            'msObjectivePct' => 0, 'msMaxPct' => 100, 'maxDiscountPct' => 0] as $k => $default) {
            $this->$k = (float) ($v[$k] ?? $default);
        }
        $this->combos = array_values(array_map(static fn ($c) => [
            'type' => ($c['type'] ?? self::COMBO_ITEM) === self::COMBO_GRUPO ? self::COMBO_GRUPO : self::COMBO_ITEM,
            'ref' => (string) $c['ref'],
            'discountPct' => (float) ($c['discountPct'] ?? 0),
        ], (array) ($v['combos'] ?? [])));
        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getOffer(): ?Offer { return $this->offer; }
    public function setOffer(Offer $v): static { $this->offer = $v; return $this; }
    public function getCode(): ?string { return $this->code; }
    public function getSortOrder(): int { return $this->sortOrder; }
    public function setSortOrder(int $v): static { $this->sortOrder = $v; return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $v): static { $this->product = $v; return $this; }
    public function isLocomotive(): bool { return $this->locomotive; }
    public function getDose(): float { return $this->dose; }
    public function getMsOfferPct(): float { return $this->msOfferPct; }
    public function getMsTriggerPct(): float { return $this->msTriggerPct; }
    public function getMsObjectivePct(): float { return $this->msObjectivePct; }
    public function getMsMaxPct(): float { return $this->msMaxPct; }
    public function getMaxDiscountPct(): float { return $this->maxDiscountPct; }
    /** @return list<array{type: string, ref: string, discountPct: float}> */
    public function getCombos(): array { return $this->combos; }
}
