<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Cliente (produtor/BP) de uma empresa. O SEGMENTO vem do CRM — índice de área plantada ponderada
 * por cultura (App\Pricing\Engine\Segmentation) — ou é informado à mão ("esse cara é um C4").
 * Sem área por cultura na safra, o cliente não é segmentado (regra do Odin).
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'idx_client_name', columns: ['company_id', 'name'])]
class Client
{
    use ValidTimestamps;

    public const SEGMENT_SOURCE_MANUAL = 'MANUAL';
    public const SEGMENT_SOURCE_CRM = 'CRM';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 160)]
    private ?string $name = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $document = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $erpCode = null;

    #[ORM\Column(length: 96, nullable: true)]
    private ?string $regional = null;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $state = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $segment = null;

    #[ORM\Column(length: 8)]
    private string $segmentSource = self::SEGMENT_SOURCE_MANUAL;

    /** Canal de venda padrão do cliente (CompanySettings::channelCodes()). */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $channel = null;

    /** Município (Futura: base da análise territorial "Lugares a Semear"). */
    #[ORM\Column(length: 96, nullable: true)]
    private ?string $city = null;

    /**
     * Volume dos últimos 12 meses na unidade da empresa (galões na Futura) — base do índice de
     * segmentação quando a empresa segmenta por VOLUME (CompanySettings::segmentationBasis()).
     */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $volume12m = null;

    /** Código IBGE do município (liga o cliente ao mapa de mercado). */
    #[ORM\Column(nullable: true)]
    private ?int $cityCode = null;

    /** Tipo de loja (Futura): T = loja de tintas, M = material de construção — base do índice de preço. */
    #[ORM\Column(length: 2, nullable: true)]
    private ?string $storeType = null;

    /** Porte da Receita: 1 = microempresa, 2 = pequeno porte, 3 = médio ou grande. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $porte = null;

    /** Situação de recompra: Abastecido | Hora de ligar | Risco de parar | Comprou 1 vez | Novo. */
    #[ORM\Column(length: 24, nullable: true)]
    private ?string $purchaseStatus = null;

    /** Código do negociador no ERP (enquanto o negociador não tem usuário no sistema). */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $negotiatorCode = null;

    /** Consultor responsável pela carteira. */
    #[ORM\ManyToOne]
    private ?User $owner = null;

    /** @var Collection<int, ClientCropArea> */
    #[ORM\OneToMany(targetEntity: ClientCropArea::class, mappedBy: 'client', cascade: ['persist'], orphanRemoval: true)]
    private Collection $cropAreas;

    public function __construct() { $this->cropAreas = new ArrayCollection(); }

    /** @return array<string, float> área (ha) por cultura na safra */
    public function areaByCulture(string $season): array
    {
        $out = [];
        foreach ($this->cropAreas as $a) {
            if ($a->getSeason() === $season) {
                $out[$a->getCulture()] = ($out[$a->getCulture()] ?? 0) + $a->getAreaHa();
            }
        }
        return $out;
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): ?string { return $this->channel; }
    public function setChannel(?string $v): static { $this->channel = $v; return $this; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getDocument(): ?string { return $this->document; }
    public function setDocument(?string $v): static { $this->document = $v; return $this; }
    public function getErpCode(): ?string { return $this->erpCode; }
    public function setErpCode(?string $v): static { $this->erpCode = $v; return $this; }
    public function getRegional(): ?string { return $this->regional; }
    public function setRegional(?string $v): static { $this->regional = $v; return $this; }
    public function getState(): ?string { return $this->state; }
    public function setState(?string $v): static { $this->state = $v; return $this; }
    public function getSegment(): ?string { return $this->segment; }
    public function setSegment(?string $v, string $source = self::SEGMENT_SOURCE_MANUAL): static { $this->segment = $v; $this->segmentSource = $source; return $this; }
    public function getSegmentSource(): string { return $this->segmentSource; }
    public function getCity(): ?string { return $this->city; }
    public function setCity(?string $v): static { $this->city = $v; return $this; }
    public function getVolume12m(): ?float { return $this->volume12m; }
    public function setVolume12m(?float $v): static { $this->volume12m = $v; return $this; }
    public function getCityCode(): ?int { return $this->cityCode; }
    public function setCityCode(?int $v): static { $this->cityCode = $v; return $this; }
    public function getStoreType(): ?string { return $this->storeType; }
    public function setStoreType(?string $v): static { $this->storeType = $v; return $this; }
    public function getPorte(): ?int { return $this->porte; }
    public function setPorte(?int $v): static { $this->porte = $v; return $this; }
    public function getPurchaseStatus(): ?string { return $this->purchaseStatus; }
    public function setPurchaseStatus(?string $v): static { $this->purchaseStatus = $v; return $this; }
    public function getNegotiatorCode(): ?string { return $this->negotiatorCode; }
    public function setNegotiatorCode(?string $v): static { $this->negotiatorCode = $v; return $this; }
    public function getOwner(): ?User { return $this->owner; }
    public function setOwner(?User $v): static { $this->owner = $v; return $this; }

    /** @return Collection<int, ClientCropArea> */
    public function getCropAreas(): Collection { return $this->cropAreas; }
    public function addCropArea(ClientCropArea $a): static
    {
        if (!$this->cropAreas->contains($a)) {
            $this->cropAreas->add($a);
            $a->setClient($this);
        }
        return $this;
    }

    public function __toString(): string { return (string) $this->name; }
}
