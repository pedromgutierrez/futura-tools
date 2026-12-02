<?php

namespace App\Entity;

use App\Repository\ClientProductMatrixEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Célula da MATRIZ CLIENTE × PRODUTO (Odin: "Configuração matriz cliente x produto"; spec v2 §4).
 * Chave de negócio = (empresa, safra, segmento do cliente, classe do produto [, canal]).
 * Canal nulo = vale para todos os canais; uma célula com canal tem precedência.
 *
 * Campos (%):
 *  - ajuste de partida: desconto sobre a lista já no PREÇO CLIENTE;
 *  - ajuste máximo: teto do desconto total sobre a lista (hipótese 2, se a empresa ligar);
 *  - autonomia por papel: {códigoDoPapel: %}, consumida pela hierarquia (cascata ou teto, §7);
 *  - benefício à vista: só quando a empresa usa o modo "por célula" (§8).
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

    /** Código do segmento do cliente (CompanySettings::segmentCodes()). */
    #[ORM\Column(length: 32)]
    private ?string $segment = null;

    /** Código da classe do produto (CompanySettings::classCodes()). */
    #[ORM\Column(length: 16)]
    private ?string $productClass = null;

    /** Canal de venda; nulo = todos. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $channel = null;

    #[ORM\Column(type: 'float')]
    private float $startAdjustmentPct = 0.0;

    #[ORM\Column(type: 'float')]
    private float $maxAdjustmentPct = 0.0;

    /** {códigoDoPapel: %} */
    #[ORM\Column(type: Types::JSON)]
    private array $roleAutonomyPct = [];

    #[ORM\Column(type: 'float')]
    private float $cashBenefitPct = 0.0;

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

    /** Formato de célula do motor (PriceMatrix). */
    public function toEngine(): array
    {
        return [
            'segment' => $this->segment,
            'productClass' => $this->productClass,
            'channel' => $this->channel,
            'startAdjustmentPct' => $this->startAdjustmentPct,
            'maxAdjustmentPct' => $this->maxAdjustmentPct,
            'roleAutonomyPct' => $this->roleAutonomyPct,
            'cashBenefitPct' => $this->cashBenefitPct,
        ];
    }

    /** Preenche os percentuais a partir do formato do motor/API. */
    public function applyValues(array $v): static
    {
        $this->startAdjustmentPct = (float) ($v['startAdjustmentPct'] ?? 0);
        $this->maxAdjustmentPct = (float) ($v['maxAdjustmentPct'] ?? 0);
        $this->cashBenefitPct = (float) ($v['cashBenefitPct'] ?? 0);
        $this->roleAutonomyPct = array_map('floatval', array_filter(
            (array) ($v['roleAutonomyPct'] ?? []),
            static fn ($x) => is_numeric($x) && (float) $x != 0.0,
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
    public function getChannel(): ?string { return $this->channel; }
    public function setChannel(?string $v): static { $this->channel = $v ?: null; return $this; }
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
