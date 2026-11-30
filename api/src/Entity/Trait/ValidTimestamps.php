<?php

namespace App\Entity\Trait;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Convenção da plataforma XAgro: flag `valid` (desativa sem apagar) + dateOfCreation/dateOfChange
 * mantidos por hooks de ciclo de vida. A entidade que usa o trait precisa de #[ORM\HasLifecycleCallbacks].
 */
trait ValidTimestamps
{
    #[ORM\Column]
    private bool $valid = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $dateOfCreation = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $dateOfChange = null;

    #[ORM\PrePersist]
    public function setInitialTimestamps(): void
    {
        $now = new \DateTimeImmutable();
        $this->dateOfCreation ??= $now;
        $this->dateOfChange ??= $now;
    }

    #[ORM\PreUpdate]
    public function refreshChangeTimestamp(): void { $this->dateOfChange = new \DateTimeImmutable(); }

    public function isValid(): bool { return $this->valid; }
    public function setValid(bool $v): static { $this->valid = $v; return $this; }
    public function getDateOfCreation(): ?\DateTimeInterface { return $this->dateOfCreation; }
    public function getDateOfChange(): ?\DateTimeInterface { return $this->dateOfChange; }
}
