<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use App\Pricing\Config\CompanySettings;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Empresa atendida pelo Zeus (indústria/distribuidor que precifica pelo hub — ex.: Sinova, Adama).
 *
 * O Zeus é PRESTAÇÃO DE SERVIÇO num hub único: todas as empresas usam o mesmo motor, cada uma com
 * seus produtos, listas, matriz e ofertas. Todo dado de negócio pertence a uma Company — é o
 * equivalente à Financier na Workflow (escopo de visibilidade).
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uq_company_slug', columns: ['slug'])]
class Company
{
    use ValidTimestamps;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 128)]
    private ?string $name = null;

    #[ORM\Column(length: 64)]
    private ?string $slug = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $document = null;

    /** Moeda padrão das negociações ("BRL" | "USD"). */
    #[ORM\Column(length: 8)]
    private string $defaultCurrency = 'BRL';

    /**
     * Configuração de precificação da empresa (taxonomia, hierarquia, canais, modos) — ver
     * App\Pricing\Config\CompanySettings. Nulo = padrão sugerido (Odin).
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $pricingSettings = null;

    public function getId(): ?int { return $this->id; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getSlug(): ?string { return $this->slug; }
    public function setSlug(string $v): static { $this->slug = $v; return $this; }
    public function getDocument(): ?string { return $this->document; }
    public function setDocument(?string $v): static { $this->document = $v; return $this; }
    public function getDefaultCurrency(): string { return $this->defaultCurrency; }
    public function setDefaultCurrency(string $v): static { $this->defaultCurrency = $v; return $this; }
    public function settings(): CompanySettings { return CompanySettings::fromArray($this->pricingSettings); }
    public function setSettings(CompanySettings $v): static { $this->pricingSettings = $v->toArray(); return $this; }

    public function __toString(): string { return (string) $this->name; }
}
