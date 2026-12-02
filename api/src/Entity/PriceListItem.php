<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Preço de um produto numa lista (planilha: aba "SetUp P&O").
 *
 * - `listPrice`: preço de lista na data-base da lista.
 * - `floorPrice`: piso absoluto do preço oferta (Preço Mínimo). 0 = sem piso.
 * - `offerBaseDiscountPct`: % Oferta Marca — desconto de oferta quando o cliente está EXATAMENTE
 *   no MS% objetivo; os catalisadores o movem para cima/baixo dentro de [`offerMin…`, `offerMax…`].
 * - `managementCost`: custo gerencial na data-base (margem). Visível só para Pricing/Admin.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_price_list_product', columns: ['price_list_id', 'product_id'])]
class PriceListItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?PriceList $priceList = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Product $product = null;

    #[ORM\Column(type: 'float')]
    private float $listPrice = 0.0;

    #[ORM\Column(type: 'float')]
    private float $floorPrice = 0.0;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $managementCost = null;

    #[ORM\Column(type: 'float')]
    private float $offerBaseDiscountPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $offerMinDiscountPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $offerMaxDiscountPct = 0.0;

    /** Cota de volume (listas AVEC). Nula = sem cota. */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $volumeQuota = null;

    public function getId(): ?int { return $this->id; }
    public function getPriceList(): ?PriceList { return $this->priceList; }
    public function setPriceList(PriceList $v): static { $this->priceList = $v; return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(Product $v): static { $this->product = $v; return $this; }
    public function getListPrice(): float { return $this->listPrice; }
    public function setListPrice(float $v): static { $this->listPrice = $v; return $this; }
    public function getFloorPrice(): float { return $this->floorPrice; }
    public function setFloorPrice(float $v): static { $this->floorPrice = $v; return $this; }
    public function getManagementCost(): ?float { return $this->managementCost; }
    public function setManagementCost(?float $v): static { $this->managementCost = $v; return $this; }
    public function getOfferBaseDiscountPct(): float { return $this->offerBaseDiscountPct; }
    public function setOfferBaseDiscountPct(float $v): static { $this->offerBaseDiscountPct = $v; return $this; }
    public function getOfferMinDiscountPct(): float { return $this->offerMinDiscountPct; }
    public function setOfferMinDiscountPct(float $v): static { $this->offerMinDiscountPct = $v; return $this; }
    public function getOfferMaxDiscountPct(): float { return $this->offerMaxDiscountPct; }
    public function setOfferMaxDiscountPct(float $v): static { $this->offerMaxDiscountPct = $v; return $this; }
    public function getVolumeQuota(): ?float { return $this->volumeQuota; }
    public function setVolumeQuota(?float $v): static { $this->volumeQuota = $v; return $this; }

    /** Formato ProductPrice do motor. */
    public function toEngine(): array
    {
        $p = $this->product;
        return [
            'productId' => (string) $p->getId(),
            'code' => $p->getCode(),
            'name' => $p->getName(),
            'unit' => $p->getUnit(),
            'productClass' => $p->getProductClass(),
            'portfolioSegment' => $p->getPortfolioSegment(),
            'packageMultiple' => $p->getPackageMultiple(),
            'listPrice' => $this->listPrice,
            'floorPrice' => $this->floorPrice,
            'offerBaseDiscountPct' => $this->offerBaseDiscountPct,
            'offerMinDiscountPct' => $this->offerMinDiscountPct,
            'offerMaxDiscountPct' => $this->offerMaxDiscountPct,
            'managementCost' => $this->managementCost,
        ];
    }
}
