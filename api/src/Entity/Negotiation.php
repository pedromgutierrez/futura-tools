<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use App\Repository\NegotiationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Negociação (Odin: tela de Negociação + Histórico). Uma cultura e uma safra por vez; com oferta,
 * venda transacional (VT) ou ambas (geram contratos separados no desmembramento).
 *
 * Guardamos as ENTRADAS (o que o consultor escolheu) e o último RESULTADO calculado. Enquanto
 * `EM_NEGOCIACAO`, a negociação é recalculada diariamente às 2h (app:negociacoes:recalcular) com
 * listas/matriz/oferta vigentes, mantendo o total negociado — regra do Odin. Fora desse status é
 * só leitura.
 */
#[ORM\Entity(repositoryClass: NegotiationRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'idx_negotiation_status', columns: ['company_id', 'status'])]
class Negotiation
{
    use ValidTimestamps;

    // Status macro do Odin (Histórico). Os da esteira OTC (aprovação, assinatura, calendarização)
    // chegam com o módulo de pedidos.
    public const STATUS_EM_NEGOCIACAO = 'EM_NEGOCIACAO';
    public const STATUS_OFERTA_INVALIDA = 'OFERTA_INVALIDA';
    public const STATUS_AGUARDANDO_AJUSTE = 'AGUARDANDO_AJUSTE';   // exceção pedida à alçada
    public const STATUS_EM_APROVACAO = 'EM_APROVACAO';
    public const STATUS_ENVIADA = 'ENVIADA';
    public const STATUS_PERDIDA = 'PERDIDA';

    public const KIND_OFERTA = 'COM_OFERTA';
    public const KIND_VT = 'VENDA_TRANSACIONAL';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Client $client = null;

    #[ORM\ManyToOne]
    private ?Offer $offer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?PriceList $priceList = null;

    #[ORM\Column(length: 16)]
    private ?string $season = null;

    #[ORM\Column(length: 64)]
    private ?string $culture = null;

    #[ORM\Column(length: 8)]
    private string $currency = 'BRL';

    #[ORM\Column(length: 16)]
    private string $payment = 'A_PRAZO';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $dueDate = null;

    /** Área da cultura negociada (ha); nula = área do CRM. */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $area = null;

    /** Canal de venda (CompanySettings::channelCodes()); escolhe lista/célula da matriz por canal. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $channel = null;

    #[ORM\Column(length: 24)]
    private string $status = self::STATUS_EM_NEGOCIACAO;

    /** Entradas por linha: [{code?, productId?, kind, volume, negotiatedPrice?}]. */
    #[ORM\Column(type: Types::JSON)]
    private array $inputs = [];

    /** Total negociado editado pelo consultor (nulo = soma dos preços oferta). Mantido no recálculo. */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $negotiatedTotal = null;

    /** Exceção aprovada pela alçada (%), aplicada abaixo do piso do consultor. */
    #[ORM\Column(type: 'float')]
    private float $approvedExceptionPct = 0.0;

    /** Último resultado do motor: {lines, totals, issues, interestFactor, calculatedAt}. */
    #[ORM\Column(type: Types::JSON)]
    private array $result = [];

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lostReason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $createdBy = null;

    public function isEditable(): bool { return $this->status === self::STATUS_EM_NEGOCIACAO; }

    public function kind(): string { return $this->offer ? self::KIND_OFERTA : self::KIND_VT; }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getClient(): ?Client { return $this->client; }
    public function setClient(Client $v): static { $this->client = $v; return $this; }
    public function getOffer(): ?Offer { return $this->offer; }
    public function setOffer(?Offer $v): static { $this->offer = $v; return $this; }
    public function getPriceList(): ?PriceList { return $this->priceList; }
    public function setPriceList(PriceList $v): static { $this->priceList = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getCulture(): ?string { return $this->culture; }
    public function setCulture(string $v): static { $this->culture = $v; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): static { $this->currency = $v; return $this; }
    public function getPayment(): string { return $this->payment; }
    public function setPayment(string $v): static { $this->payment = $v; return $this; }
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function setDueDate(\DateTimeImmutable $v): static { $this->dueDate = $v; return $this; }
    public function getArea(): ?float { return $this->area; }
    public function setArea(?float $v): static { $this->area = $v; return $this; }
    public function getChannel(): ?string { return $this->channel; }
    public function setChannel(?string $v): static { $this->channel = $v; return $this; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): static { $this->status = $v; return $this; }
    public function getInputs(): array { return $this->inputs; }
    public function setInputs(array $v): static { $this->inputs = array_values($v); return $this; }
    public function getNegotiatedTotal(): ?float { return $this->negotiatedTotal; }
    public function setNegotiatedTotal(?float $v): static { $this->negotiatedTotal = $v; return $this; }
    public function getApprovedExceptionPct(): float { return $this->approvedExceptionPct; }
    public function setApprovedExceptionPct(float $v): static { $this->approvedExceptionPct = $v; return $this; }
    public function getResult(): array { return $this->result; }
    public function setResult(array $v): static { $this->result = $v; return $this; }
    public function getLostReason(): ?string { return $this->lostReason; }
    public function setLostReason(?string $v): static { $this->lostReason = $v; return $this; }
    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(User $v): static { $this->createdBy = $v; return $this; }
}
