<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Condição financeira de uma safra/cultura (planilha: SetUp Geral — "Data Início Cobrança Juros",
 * "Prazo Máximo Vecto", taxa mensal; Fonte Geral!CG:CH — dias extras por cultura).
 *
 * O motor aplica juros simples mensais de `interestStartDate` até o vencimento escolhido, e
 * antecipação (sinal negativo) quando o vencimento é anterior a essa data.
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uq_financial_term', columns: ['company_id', 'season', 'culture', 'currency'])]
class FinancialTerm
{
    use ValidTimestamps;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 16)]
    private ?string $season = null;

    #[ORM\Column(length: 64)]
    private ?string $culture = null;

    #[ORM\Column(length: 8)]
    private string $currency = 'BRL';

    /** Taxa de juros mensal simples (%), ex.: 1.5. */
    #[ORM\Column(type: 'float')]
    private float $monthlyInterestPct = 0.0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $interestStartDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $maxDueDate = null;

    #[ORM\Column(type: 'integer')]
    private int $cultureDaysOffset = 0;

    /**
     * ANTECIPAÇÃO (vencimento antes do início de cobrança): o preço é função do tempo nos dois
     * sentidos (decisão do Rodrigo). Desligar reproduz a planilha legada, que zerava a antecipação.
     */
    #[ORM\Column]
    private bool $applyAnticipation = true;

    /** Taxa mensal de antecipação (%). Nula = usa a taxa de juros. */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $monthlyAnticipationPct = null;

    public function toEngine(): array
    {
        return [
            'monthlyInterestPct' => $this->monthlyInterestPct,
            'interestStartDate' => $this->interestStartDate->format('Y-m-d'),
            'cultureDaysOffset' => $this->cultureDaysOffset,
            'applyAnticipation' => $this->applyAnticipation,
            'monthlyAnticipationPct' => $this->monthlyAnticipationPct,
        ];
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getCulture(): ?string { return $this->culture; }
    public function setCulture(string $v): static { $this->culture = $v; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): static { $this->currency = $v; return $this; }
    public function getMonthlyInterestPct(): float { return $this->monthlyInterestPct; }
    public function setMonthlyInterestPct(float $v): static { $this->monthlyInterestPct = $v; return $this; }
    public function getInterestStartDate(): ?\DateTimeImmutable { return $this->interestStartDate; }
    public function setInterestStartDate(\DateTimeImmutable $v): static { $this->interestStartDate = $v; return $this; }
    public function getMaxDueDate(): ?\DateTimeImmutable { return $this->maxDueDate; }
    public function setMaxDueDate(?\DateTimeImmutable $v): static { $this->maxDueDate = $v; return $this; }
    public function getCultureDaysOffset(): int { return $this->cultureDaysOffset; }
    public function setCultureDaysOffset(int $v): static { $this->cultureDaysOffset = $v; return $this; }
    public function isApplyAnticipation(): bool { return $this->applyAnticipation; }
    public function setApplyAnticipation(bool $v): static { $this->applyAnticipation = $v; return $this; }
    public function getMonthlyAnticipationPct(): ?float { return $this->monthlyAnticipationPct; }
    public function setMonthlyAnticipationPct(?float $v): static { $this->monthlyAnticipationPct = $v; return $this; }
}
