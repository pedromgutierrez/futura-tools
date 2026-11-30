<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Item (slot) de uma oferta estruturada. Slot = "F{fase}C{1..5}" (catalisador) ou "F{fase}P#{n}"
 * (posição extra: recebe desconto, não catalisa).
 *
 * Um slot pode estar parametrizado SEM produto: continua existindo como catalisador (desvio −100,
 * "nada comprado") — comportamento fiel à planilha, ver docs §7.1.
 *
 * MS%: `msOfferPct` = mínimo obrigatório (volume) · `msMinPct` = gatilho de catalisação ·
 * `msObjectivePct` = desconto cheio · `msMaxPct` = teto de volume.
 * Fatores (%): `selfFactorPct` pesa o desvio do próprio MS%; `catalystFactors` = {slot: %};
 * `phaseTotalFactors` = {fase: %}. `volumeLinks` modela a venda casada manual da planilha.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_offer_slot', columns: ['offer_id', 'slot'])]
class OfferItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Offer $offer = null;

    #[ORM\Column(length: 16)]
    private ?string $slot = null;

    #[ORM\Column(type: 'smallint')]
    private int $phase = 1;

    /** 1..5 para catalisadores; nulo para posições extras. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $position = null;

    #[ORM\Column(type: 'smallint')]
    private int $sortOrder = 0;

    #[ORM\ManyToOne]
    private ?Product $product = null;

    /** Produto locomotiva = puxador do ajuste (informativo na tela). */
    #[ORM\Column]
    private bool $locomotive = false;

    #[ORM\Column(type: 'float')] private float $adoptionPct = 0.0;
    #[ORM\Column(type: 'float')] private float $usePct = 0.0;
    #[ORM\Column(type: 'float')] private float $dose = 0.0;
    /** MS% Oferta — mínimo obrigatório (volume mínimo) para o cliente levar a oferta. */
    #[ORM\Column(type: 'float')] private float $msOfferPct = 0.0;
    /** MS% Mínimo = GATILHO: a partir dele o item passa a catalisar o desconto dos outros. */
    #[ORM\Column(type: 'float')] private float $msMinPct = 0.0;
    #[ORM\Column(type: 'float')] private float $msObjectivePct = 0.0;
    #[ORM\Column(type: 'float')] private float $msMaxPct = 0.0;
    #[ORM\Column(type: 'float')] private float $selfFactorPct = 0.0;

    #[ORM\Column(type: Types::JSON)]
    private array $catalystFactors = [];

    #[ORM\Column(type: Types::JSON)]
    private array $phaseTotalFactors = [];

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $volumeLinks = null;

    /** Formato OfferItem do motor. */
    public function toEngine(): array
    {
        $out = [
            'slot' => $this->slot,
            'phase' => $this->phase,
            'position' => $this->position,
            'productId' => $this->product ? (string) $this->product->getId() : null,
            'adoptionPct' => $this->adoptionPct,
            'usePct' => $this->usePct,
            'dose' => $this->dose,
            'msOfferPct' => $this->msOfferPct,
            'msMinPct' => $this->msMinPct,
            'msObjectivePct' => $this->msObjectivePct,
            'msMaxPct' => $this->msMaxPct,
            'selfFactorPct' => $this->selfFactorPct,
            'catalystFactorsPct' => (object) $this->catalystFactors,
            'phaseTotalFactorsPct' => (object) $this->phaseTotalFactors,
        ];
        if ($this->volumeLinks) {
            $out['volumeLinks'] = $this->volumeLinks;
        }
        return $out;
    }

    /** Aplica os parâmetros vindos da API/importação (formato do motor). */
    public function applyValues(array $v): static
    {
        $this->slot = (string) $v['slot'];
        $this->phase = (int) $v['phase'];
        $this->position = isset($v['position']) ? (int) $v['position'] : null;
        $this->locomotive = (bool) ($v['locomotive'] ?? false);
        foreach (['adoptionPct', 'usePct', 'dose', 'msOfferPct', 'msMinPct', 'msObjectivePct', 'msMaxPct', 'selfFactorPct'] as $k) {
            $this->$k = (float) ($v[$k] ?? 0);
        }
        $this->catalystFactors = array_map('floatval', (array) ($v['catalystFactorsPct'] ?? []));
        $this->phaseTotalFactors = array_map('floatval', (array) ($v['phaseTotalFactorsPct'] ?? []));
        $this->volumeLinks = $v['volumeLinks'] ?? null;
        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getOffer(): ?Offer { return $this->offer; }
    public function setOffer(Offer $v): static { $this->offer = $v; return $this; }
    public function getSlot(): ?string { return $this->slot; }
    public function getPhase(): int { return $this->phase; }
    public function getPosition(): ?int { return $this->position; }
    public function getSortOrder(): int { return $this->sortOrder; }
    public function setSortOrder(int $v): static { $this->sortOrder = $v; return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $v): static { $this->product = $v; return $this; }
    public function isLocomotive(): bool { return $this->locomotive; }
    public function getAdoptionPct(): float { return $this->adoptionPct; }
    public function getUsePct(): float { return $this->usePct; }
    public function getDose(): float { return $this->dose; }
    public function getMsOfferPct(): float { return $this->msOfferPct; }
    public function getMsMinPct(): float { return $this->msMinPct; }
    public function getMsObjectivePct(): float { return $this->msObjectivePct; }
    public function getMsMaxPct(): float { return $this->msMaxPct; }
    public function getSelfFactorPct(): float { return $this->selfFactorPct; }
    public function getCatalystFactors(): array { return $this->catalystFactors; }
    public function getPhaseTotalFactors(): array { return $this->phaseTotalFactors; }
    public function getVolumeLinks(): ?array { return $this->volumeLinks; }
}
