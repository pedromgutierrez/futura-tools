<?php

namespace App\Entity;

use App\Entity\Trait\ValidTimestamps;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * OFERTA ESTRUTURADA / manejo (Odin: "Configuração da oferta (CRD)"; planilha: aba "SetUp Oferta").
 *
 * Um pacote (bundle) de produtos por cultura e safra em que o desconto de cada item depende do
 * market share que o cliente dá a ele e aos seus CATALISADORES (venda casada) — spec v2 §5:
 *  - ITENS: lista de produtos com dose, adoção, uso e MS% (oferta, gatilho, objetivo, máximo);
 *  - GRUPOS (opcionais): conjuntos nomeados de itens ("Fungicidas"), com share agregado;
 *  - COMBOS: em cada item, pares catalisador (item ou grupo) → desconto do combo (%).
 *
 * Restrições (spec B): sem autonomia adicional, sem preços visíveis ao comercial e limites de
 * autonomia por papel próprios da oferta (vale o menor entre oferta e matriz).
 *
 * Ciclo de vida (salvamento automático do Odin): RASCUNHO (editável) → ATIVA → INATIVA.
 * Ativa não se edita: copia-se para um novo rascunho (auditoria).
 */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class Offer
{
    use ValidTimestamps;

    public const STATUS_RASCUNHO = 'RASCUNHO';
    public const STATUS_ATIVA = 'ATIVA';
    public const STATUS_INATIVA = 'INATIVA';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 128)]
    private ?string $name = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 16)]
    private ?string $season = null;

    #[ORM\Column(length: 64)]
    private ?string $culture = null;

    #[ORM\Column(length: 8)]
    private string $currency = 'BRL';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_RASCUNHO;

    /** Regionais em que a oferta vale (obrigatório ≥ 1 para ativar). */
    #[ORM\Column(type: Types::JSON)]
    private array $regionals = [];

    /** Modalidades de pagamento aceitas (obrigatório ≥ 1 para ativar). */
    #[ORM\Column(type: Types::JSON)]
    private array $paymentModalities = [];

    /** Canais de venda em que a oferta vale (vazio = todos). */
    #[ORM\Column(type: Types::JSON)]
    private array $channels = [];

    /** Grupos: [{code, name, items: [códigos], msTriggerPct?, msObjectivePct?}]. ("groups" é reservada no MySQL 8.) */
    #[ORM\Column(name: 'offer_groups', type: Types::JSON)]
    private array $groups = [];

    /** Restrição: bloqueia autonomia do papel e exceção nesta oferta. */
    #[ORM\Column]
    private bool $noExtraAutonomy = false;

    /** Restrição: o comercial vê só o total, não os preços unitários. */
    #[ORM\Column]
    private bool $hidePrices = false;

    /** Restrição: limite de autonomia por papel desta oferta {códigoDoPapel: %}. */
    #[ORM\Column(type: Types::JSON)]
    private array $roleAutonomyCapPct = [];

    #[ORM\ManyToOne]
    private ?PriceList $priceList = null;

    /** @var Collection<int, OfferItem> */
    #[ORM\OneToMany(targetEntity: OfferItem::class, mappedBy: 'offer', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => 'ASC'])]
    private Collection $items;

    public function __construct() { $this->items = new ArrayCollection(); }

    public function isEditable(): bool { return $this->status === self::STATUS_RASCUNHO; }

    public function isAvailableOn(\DateTimeImmutable $day): bool
    {
        return $this->isValid() && $this->status === self::STATUS_ATIVA
            && ($this->validFrom === null || $this->validFrom <= $day)
            && ($this->validTo === null || $this->validTo >= $day);
    }

    /** Formato Offer do motor. */
    public function toEngine(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'safra' => $this->season,
            'culture' => $this->culture,
            'groups' => $this->groups,
            'restrictions' => $this->restrictions(),
            'items' => array_map(static fn (OfferItem $i) => $i->toEngine(), $this->items->toArray()),
        ];
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(Company $v): static { $this->company = $v; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $v): static { $this->description = $v; return $this; }
    public function getSeason(): ?string { return $this->season; }
    public function setSeason(string $v): static { $this->season = $v; return $this; }
    public function getCulture(): ?string { return $this->culture; }
    public function setCulture(string $v): static { $this->culture = $v; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): static { $this->currency = $v; return $this; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(?\DateTimeImmutable $v): static { $this->validFrom = $v; return $this; }
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    public function setValidTo(?\DateTimeImmutable $v): static { $this->validTo = $v; return $this; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): static { $this->status = $v; return $this; }
    public function getRegionals(): array { return $this->regionals; }
    public function setRegionals(array $v): static { $this->regionals = array_values($v); return $this; }
    public function getPaymentModalities(): array { return $this->paymentModalities; }
    public function setPaymentModalities(array $v): static { $this->paymentModalities = array_values($v); return $this; }
    public function getChannels(): array { return $this->channels; }
    public function setChannels(array $v): static { $this->channels = array_values($v); return $this; }
    public function getGroups(): array { return $this->groups; }
    public function setGroups(array $v): static
    {
        $this->groups = array_values(array_map(static fn ($g) => [
            'code' => (string) $g['code'],
            'name' => (string) ($g['name'] ?? $g['code']),
            'items' => array_values(array_map('strval', (array) ($g['items'] ?? []))),
            'msTriggerPct' => isset($g['msTriggerPct']) && $g['msTriggerPct'] !== '' ? (float) $g['msTriggerPct'] : null,
            'msObjectivePct' => isset($g['msObjectivePct']) && $g['msObjectivePct'] !== '' ? (float) $g['msObjectivePct'] : null,
        ], $v));
        return $this;
    }
    public function isNoExtraAutonomy(): bool { return $this->noExtraAutonomy; }
    public function setNoExtraAutonomy(bool $v): static { $this->noExtraAutonomy = $v; return $this; }
    public function isHidePrices(): bool { return $this->hidePrices; }
    public function setHidePrices(bool $v): static { $this->hidePrices = $v; return $this; }
    public function getRoleAutonomyCapPct(): array { return $this->roleAutonomyCapPct; }
    public function setRoleAutonomyCapPct(array $v): static
    {
        $this->roleAutonomyCapPct = array_map('floatval', array_filter($v, static fn ($x) => $x !== null && $x !== ''));
        return $this;
    }

    /** @return array{noExtraAutonomy: bool, hidePrices: bool, roleAutonomyCapPct: array<string, float>} */
    public function restrictions(): array
    {
        return ['noExtraAutonomy' => $this->noExtraAutonomy, 'hidePrices' => $this->hidePrices, 'roleAutonomyCapPct' => $this->roleAutonomyCapPct];
    }
    public function getPriceList(): ?PriceList { return $this->priceList; }
    public function setPriceList(?PriceList $v): static { $this->priceList = $v; return $this; }

    /** @return Collection<int, OfferItem> */
    public function getItems(): Collection { return $this->items; }
    public function addItem(OfferItem $i): static
    {
        if (!$this->items->contains($i)) {
            $this->items->add($i);
            $i->setOffer($this);
        }
        return $this;
    }
    public function clearItems(): static { $this->items->clear(); return $this; }

    public function __toString(): string { return (string) $this->name; }
}
