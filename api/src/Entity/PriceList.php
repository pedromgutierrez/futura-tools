<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lista de preços (Odin: "Lista Padrão" e "Listas de Campanha"; AVEC = campanha com cota de volume).
 *
 * Os preços são na DATA-BASE (`baseDate`, a data de carência da safra): juros/antecipação até o
 * vencimento são aplicados pelo motor. Uma negociação usa uma lista por vez.
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class PriceList
{
    use ValidTimestamps;

    public const KIND_PADRAO = 'PADRAO';
    public const KIND_CAMPANHA = 'CAMPANHA';
    public const KIND_AVEC = 'AVEC';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 128)]
    private ?string $name = null;

    #[ORM\Column(length: 16)]
    private string $kind = self::KIND_PADRAO;

    /** Safra no formato "2024/2025". */
    #[ORM\Column(length: 16)]
    private ?string $season = null;

    #[ORM\Column(length: 8)]
    private string $currency = 'BRL';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $baseDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    /** Formas de pagamento habilitadas (["A_VISTA","A_PRAZO",…]). Vazio = todas. */
    #[ORM\Column(type: Types::JSON)]
    private array $paymentModalities = [];

    /** @var Collection<int, PriceListItem> */
    /** Canais de venda em que a lista vale (vazio = todos). */
    #[ORM\Column(type: Types::JSON)]
    private array $channels = [];

    #[ORM\OneToMany(targetEntity: PriceListItem::class, mappedBy: 'priceList', cascade: ['persist'], orphanRemoval: true)]
    private Collection $items;

    public function __construct() { $this->items = new ArrayCollection(); }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getKind(): string { return $this->kind; }
    public function setKind(string $v): static { $this->kind = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): static { $this->currency = $v; return $this; }
    public function getBaseDate(): ?\DateTimeImmutable { return $this->baseDate; }
    public function setBaseDate(\DateTimeImmutable $v): static { $this->baseDate = $v; return $this; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(?\DateTimeImmutable $v): static { $this->validFrom = $v; return $this; }
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    public function setValidTo(?\DateTimeImmutable $v): static { $this->validTo = $v; return $this; }
    public function getChannels(): array { return $this->channels; }
    public function setChannels(array $v): static { $this->channels = array_values($v); return $this; }
    public function allowsChannel(?string $channel): bool { return !$this->channels || $channel === null || \in_array($channel, $this->channels, true); }
    public function getPaymentModalities(): array { return $this->paymentModalities; }
    public function setPaymentModalities(array $v): static { $this->paymentModalities = array_values($v); return $this; }

    /** @return Collection<int, PriceListItem> */
    public function getItems(): Collection { return $this->items; }
    public function addItem(PriceListItem $i): static
    {
        if (!$this->items->contains($i)) {
            $this->items->add($i);
            $i->setPriceList($this);
        }
        return $this;
    }

    public function isAvailableOn(\DateTimeImmutable $day): bool
    {
        return $this->isValid()
            && ($this->validFrom === null || $this->validFrom <= $day)
            && ($this->validTo === null || $this->validTo >= $day);
    }

    public function __toString(): string { return (string) $this->name; }
}
