<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\ORM\Mapping as ORM;

/**
 * Perfil de negociação do usuário (planilha: "Cadastro Negociadores" + Fonte Geral!AD:AE).
 *
 * - `amiGroup` escolhe a coluna de AMI (ajuste máximo individual) da matriz cliente × produto.
 * - `maxIndividualAdjustmentSharePct` é o quanto do ajuste máximo o perfil alcança no modo
 *   individual — define o PREÇO MÍNIMO (Distribuidor 50, RTV/GRV 95, DN/Admin 100).
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uq_profile_name', columns: ['company_id', 'name'])]
class PricingProfile
{
    use ValidTimestamps;

    public const AMI_GROUPS = ['DISTRIBUIDOR', 'RTV', 'GRV', 'DN'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 64)]
    private ?string $name = null;

    #[ORM\Column(length: 16)]
    private string $amiGroup = 'DN';

    #[ORM\Column(type: 'float')]
    private float $maxIndividualAdjustmentSharePct = 100.0;

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getAmiGroup(): string { return $this->amiGroup; }
    public function setAmiGroup(string $v): static
    {
        if (!\in_array($v, self::AMI_GROUPS, true)) {
            throw new \InvalidArgumentException("Grupo de AMI inválido: $v");
        }
        $this->amiGroup = $v;
        return $this;
    }
    public function getMaxIndividualAdjustmentSharePct(): float { return $this->maxIndividualAdjustmentSharePct; }
    public function setMaxIndividualAdjustmentSharePct(float $v): static { $this->maxIndividualAdjustmentSharePct = $v; return $this; }

    /** @return array{name: string, amiGroup: string, maxIndividualAdjustmentSharePct: float} */
    public function toEngine(): array
    {
        return ['name' => (string) $this->name, 'amiGroup' => $this->amiGroup, 'maxIndividualAdjustmentSharePct' => $this->maxIndividualAdjustmentSharePct];
    }
}
