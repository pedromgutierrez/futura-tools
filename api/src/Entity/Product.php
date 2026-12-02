<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\ORM\Mapping as ORM;

/**
 * Produto (agrupador comercial) da empresa. No Odin vinha da integração de produto do SAP.
 *
 * - `productClass`: A (maior margem, especialidades) … S (sementes/genéricos), F (fertilizantes).
 *   É um dos dois eixos da matriz cliente × produto.
 * - `portfolioSegment`: SEMENTES | FERTILIZANTES | DEFENSIVOS | ESPECIALIDADES — agrupa a tela,
 *   separa OVs e define a previsão mínima de entrega.
 * - `packageMultiple`: múltiplo de venda (embalagem); volumes arredondam para cima nele.
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uq_product_code', columns: ['company_id', 'code'])]
class Product
{
    use ValidTimestamps;

    public const SEGMENTS = ['SEMENTES', 'FERTILIZANTES', 'DEFENSIVOS', 'ESPECIALIDADES'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    /** Código do agrupador (SAP/ERP) ou o próprio nome comercial quando não houver código. */
    #[ORM\Column(length: 96)]
    private ?string $code = null;

    #[ORM\Column(length: 160)]
    private ?string $name = null;

    #[ORM\Column(length: 16)]
    private string $unit = 'L';

    #[ORM\Column(length: 16)]
    private string $productClass = 'C';

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $portfolioSegment = null;

    #[ORM\Column(length: 96, nullable: true)]
    private ?string $subsegment = null;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $activeIngredient = null;

    #[ORM\Column(length: 96, nullable: true)]
    private ?string $brand = null;

    #[ORM\Column(type: 'float')]
    private float $packageMultiple = 1.0;

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getCode(): ?string { return $this->code; }
    public function setCode(string $v): static { $this->code = $v; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getUnit(): string { return $this->unit; }
    public function setUnit(string $v): static { $this->unit = $v; return $this; }
    public function getProductClass(): string { return $this->productClass; }
    public function setProductClass(string $v): static { $this->productClass = $v; return $this; }
    public function getPortfolioSegment(): ?string { return $this->portfolioSegment; }
    /**
     * O segmento de portfólio é da configuração da empresa (CompanySettings::portfolioSegments());
     * SEGMENTS é só o padrão do agro. Aqui valida apenas o formato.
     */
    public function setPortfolioSegment(?string $v): static
    {
        if ($v !== null && (trim($v) === '' || mb_strlen($v) > 16)) {
            throw new \InvalidArgumentException("Segmento de portfólio inválido: $v");
        }
        $this->portfolioSegment = $v;
        return $this;
    }
    public function getSubsegment(): ?string { return $this->subsegment; }
    public function setSubsegment(?string $v): static { $this->subsegment = $v; return $this; }
    public function getActiveIngredient(): ?string { return $this->activeIngredient; }
    public function setActiveIngredient(?string $v): static { $this->activeIngredient = $v; return $this; }
    public function getBrand(): ?string { return $this->brand; }
    public function setBrand(?string $v): static { $this->brand = $v; return $this; }
    public function getPackageMultiple(): float { return $this->packageMultiple; }
    public function setPackageMultiple(float $v): static { $this->packageMultiple = $v; return $this; }

    public function __toString(): string { return (string) $this->name; }
}
