<?php

namespace App\Entity;

use App\Repository\ClientProductMatrixEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Linha da MATRIZ CLIENTE × PRODUTO (Odin: "Configuração matriz cliente x produto";
 * planilha: Fonte Geral!O:AC). Chave de negócio = (empresa, safra, segmento do cliente, classe do produto).
 *
 * APPEND-ONLY, por auditoria (regra 1 do Odin): uma linha nunca é editada. Mudou um percentual?
 * Cria-se uma linha nova e a anterior da mesma chave tem a vigência encerrada em D-1 do início da
 * nova (regra 2) — ver ClientProductMatrixService::adicionar(). Status é derivado das datas:
 *   PROGRAMADA (início no futuro) · ATIVA · INATIVA (vigência encerrada) · CANCELADA (futura, cancelada à mão).
 */
#[ORM\Entity(repositoryClass: ClientProductMatrixEntryRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'idx_matrix_key', columns: ['company_id', 'season', 'segment', 'product_class'])]
class ClientProductMatrixEntry
{
    public const STATUS_ATIVA = 'ATIVA';
    public const STATUS_INATIVA = 'INATIVA';
    public const STATUS_PROGRAMADA = 'PROGRAMADA';
    public const STATUS_CANCELADA = 'CANCELADA';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 16)]
    private ?string $season = null;

    /** Segmento do cliente: VIP, C1…C4, Pool C1, Mega VIP… */
    #[ORM\Column(length: 32)]
    private ?string $segment = null;

    /** Classe do produto: A, B, C, D, S, F. */
    #[ORM\Column(length: 4)]
    private ?string $productClass = null;

    #[ORM\Column(type: 'float')]
    private float $maxAdjustmentPct = 0.0;

    /** Fração (%) do ajuste máximo já embutida no preço cliente. */
    #[ORM\Column(type: 'float')]
    private float $initialIndividualAdjustmentSharePct = 50.0;

    #[ORM\Column(type: 'float')]
    private float $maxCollectiveAdjustmentPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $collectiveOverPricePct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $initialCollectiveAdjustmentSharePct = 50.0;

    #[ORM\Column(type: 'float')]
    private float $amiDistribuidorPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $amiRtvPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $amiGrvPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $amiDnPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $cashDiscountPct = 0.0;

    /**
     * Ajuste ADICIONAL por papel (Odin V2): {RTV, GRV, DN, DISTRIBUIDOR} em %. Aplicado em cascata
     * sobre o preço já descontado (RTV → GRV → DN até o papel do usuário); define o piso negociável.
     */
    #[ORM\Column(type: Types::JSON)]
    private array $roleAdditionalAdjustmentPct = [];

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\ManyToOne]
    private ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $dateOfCreation = null;

    #[ORM\PrePersist]
    public function setInitialTimestamps(): void { $this->dateOfCreation ??= new \DateTimeImmutable(); }

    public function statusOn(\DateTimeImmutable $day): string
    {
        if ($this->cancelledAt !== null) {
            return self::STATUS_CANCELADA;
        }
        if ($this->validFrom > $day) {
            return self::STATUS_PROGRAMADA;
        }
        if ($this->validTo !== null && $this->validTo < $day) {
            return self::STATUS_INATIVA;
        }
        return self::STATUS_ATIVA;
    }

    /** Formato ClientProductMatrixEntry do motor. */
    public function toEngine(): array
    {
        return [
            'segment' => $this->segment,
            'productClass' => $this->productClass,
            'maxAdjustmentPct' => $this->maxAdjustmentPct,
            'initialIndividualAdjustmentSharePct' => $this->initialIndividualAdjustmentSharePct,
            'maxCollectiveAdjustmentPct' => $this->maxCollectiveAdjustmentPct,
            'collectiveOverPricePct' => $this->collectiveOverPricePct,
            'initialCollectiveAdjustmentSharePct' => $this->initialCollectiveAdjustmentSharePct,
            'amiPct' => ['DISTRIBUIDOR' => $this->amiDistribuidorPct, 'RTV' => $this->amiRtvPct, 'GRV' => $this->amiGrvPct, 'DN' => $this->amiDnPct],
            'cashDiscountPct' => $this->cashDiscountPct,
            'roleAdditionalAdjustmentPct' => $this->roleAdditionalAdjustmentPct,
        ];
    }

    /** Preenche os percentuais a partir do formato do motor/API. */
    public function applyValues(array $v): static
    {
        $this->maxAdjustmentPct = (float) ($v['maxAdjustmentPct'] ?? 0);
        $this->initialIndividualAdjustmentSharePct = (float) ($v['initialIndividualAdjustmentSharePct'] ?? 50);
        $this->maxCollectiveAdjustmentPct = (float) ($v['maxCollectiveAdjustmentPct'] ?? 0);
        $this->collectiveOverPricePct = (float) ($v['collectiveOverPricePct'] ?? 0);
        $this->initialCollectiveAdjustmentSharePct = (float) ($v['initialCollectiveAdjustmentSharePct'] ?? 50);
        $ami = $v['amiPct'] ?? [];
        $this->amiDistribuidorPct = (float) ($ami['DISTRIBUIDOR'] ?? 0);
        $this->amiRtvPct = (float) ($ami['RTV'] ?? 0);
        $this->amiGrvPct = (float) ($ami['GRV'] ?? 0);
        $this->amiDnPct = (float) ($ami['DN'] ?? 0);
        $this->cashDiscountPct = (float) ($v['cashDiscountPct'] ?? 0);
        $this->roleAdditionalAdjustmentPct = array_map('floatval', array_filter(
            (array) ($v['roleAdditionalAdjustmentPct'] ?? []),
            static fn ($x, $k) => \in_array($k, ['RTV', 'GRV', 'DN', 'DISTRIBUIDOR'], true) && (float) $x != 0.0,
            ARRAY_FILTER_USE_BOTH,
        ));
        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getSegment(): ?string { return $this->segment; }
    public function setSegment(string $v): static { $this->segment = $v; return $this; }
    public function getProductClass(): ?string { return $this->productClass; }
    public function setProductClass(string $v): static { $this->productClass = $v; return $this; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(\DateTimeImmutable $v): static { $this->validFrom = $v; return $this; }
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    public function setValidTo(?\DateTimeImmutable $v): static { $this->validTo = $v; return $this; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function cancel(): static { $this->cancelledAt = new \DateTimeImmutable(); return $this; }
    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(?User $v): static { $this->createdBy = $v; return $this; }
    public function getDateOfCreation(): ?\DateTimeInterface { return $this->dateOfCreation; }
}
