<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Pedido de EXCEÇÃO à alçada (spec v2 §7 — o antigo "ajuste coletivo"; nome da tabela mantido).
 *
 * Substitui a "senha diária" da planilha (VBA calculaSenha: dia × valor fixo + código + símbolo),
 * que liberava o % sem deixar rastro. Aqui o consultor pede um %, com justificativa; quem está
 * acima dele na hierarquia decide até o próprio teto de exceção (ou reprova com motivo) e tudo
 * fica registrado.
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class CollectiveAdjustmentRequest
{
    use ValidTimestamps;

    public const STATUS_PENDENTE = 'PENDENTE';
    public const STATUS_APROVADO = 'APROVADO';
    public const STATUS_REPROVADO = 'REPROVADO';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Negotiation $negotiation = null;

    #[ORM\Column(type: 'float')]
    private float $requestedPct = 0.0;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $approvedPct = null;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_PENDENTE;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $justification = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $decisionReason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $requestedBy = null;

    #[ORM\ManyToOne]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    public function decide(User $by, bool $approve, ?float $approvedPct, ?string $reason): static
    {
        if ($this->status !== self::STATUS_PENDENTE) {
            throw new \LogicException('Pedido de ajuste já decidido.');
        }
        if (!$approve && !trim((string) $reason)) {
            throw new \InvalidArgumentException('Reprovação exige motivo.');
        }
        $this->status = $approve ? self::STATUS_APROVADO : self::STATUS_REPROVADO;
        $this->approvedPct = $approve ? ($approvedPct ?? $this->requestedPct) : null;
        $this->decisionReason = $reason;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();
        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getNegotiation(): ?Negotiation { return $this->negotiation; }
    public function setNegotiation(Negotiation $v): static { $this->negotiation = $v; return $this; }
    public function getRequestedPct(): float { return $this->requestedPct; }
    public function setRequestedPct(float $v): static { $this->requestedPct = $v; return $this; }
    public function getApprovedPct(): ?float { return $this->approvedPct; }
    public function getStatus(): string { return $this->status; }
    public function getJustification(): ?string { return $this->justification; }
    public function setJustification(?string $v): static { $this->justification = $v; return $this; }
    public function getDecisionReason(): ?string { return $this->decisionReason; }
    public function getRequestedBy(): ?User { return $this->requestedBy; }
    public function setRequestedBy(User $v): static { $this->requestedBy = $v; return $this; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
}
