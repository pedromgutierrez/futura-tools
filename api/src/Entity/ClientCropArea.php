<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Área plantada por cultura por safra (CRM: aba "Safras e Culturas" do Clover/Salesforce).
 * Base do volume potencial da oferta E do índice de segmentação do cliente.
 * Regra do Odin: não se edita área durante a safra (o reprocessamento diário não recalcula área).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_crop_area', columns: ['client_id', 'season', 'culture', 'property'])]
class ClientCropArea
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'cropAreas')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Client $client = null;

    #[ORM\Column(length: 16)]
    private ?string $season = null;

    #[ORM\Column(length: 64)]
    private ?string $culture = null;

    /** Propriedade/fazenda (nome ou código SAP). '' = área consolidada do cliente. */
    #[ORM\Column(length: 128)]
    private string $property = '';

    #[ORM\Column(type: 'float')]
    private float $areaHa = 0.0;

    public function getId(): ?int { return $this->id; }
    public function getClient(): ?Client { return $this->client; }
    public function setClient(Client $v): static { $this->client = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getCulture(): ?string { return $this->culture; }
    public function setCulture(string $v): static { $this->culture = $v; return $this; }
    public function getProperty(): string { return $this->property; }
    public function setProperty(string $v): static { $this->property = $v; return $this; }
    public function getAreaHa(): float { return $this->areaHa; }
    public function setAreaHa(float $v): static { $this->areaHa = $v; return $this; }
}
