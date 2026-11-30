<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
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
     * O "ajuste máximo" da matriz é TETO do desconto total sobre a lista (cliente + oferta +
     * autonomia) — hipótese 2 da especificação v2. Desligar reproduz a planilha legada.
     */
    #[ORM\Column]
    private bool $capTotalDiscountAtMatrixMax = true;

    public function getId(): ?int { return $this->id; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getSlug(): ?string { return $this->slug; }
    public function setSlug(string $v): static { $this->slug = $v; return $this; }
    public function getDocument(): ?string { return $this->document; }
    public function setDocument(?string $v): static { $this->document = $v; return $this; }
    public function getDefaultCurrency(): string { return $this->defaultCurrency; }
    public function setDefaultCurrency(string $v): static { $this->defaultCurrency = $v; return $this; }
    public function isCapTotalDiscountAtMatrixMax(): bool { return $this->capTotalDiscountAtMatrixMax; }
    public function setCapTotalDiscountAtMatrixMax(bool $v): static { $this->capTotalDiscountAtMatrixMax = $v; return $this; }

    public function __toString(): string { return (string) $this->name; }
}
