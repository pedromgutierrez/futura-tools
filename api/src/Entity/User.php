<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Usuário do Zeus (login por e-mail, lexik JWT — mesmo padrão da plataforma XAgro).
 *
 * Papéis de SISTEMA: ROLE_ADMIN (hub), ROLE_PRICING (configura matriz/ofertas/listas e vê custo e
 * margem), ROLE_COMERCIAL (negocia a própria carteira).
 *
 * Papel COMERCIAL (`commercialRole`): posição na hierarquia da empresa (padrão Consultor → Gerente →
 * Diretor). Define a autonomia de preço e quem decide exceções de quem (cadeia de alçada).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uq_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private ?string $email = null;

    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column]
    private ?string $password = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $name = null;

    #[ORM\Column]
    private bool $valid = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $dateOfCreation = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $dateOfChange = null;

    /** Empresa (tenant) do usuário. Nulo = operador do hub Zeus (vê todas). */
    #[ORM\ManyToOne]
    private ?Company $company = null;

    /** Código do papel na hierarquia comercial da empresa (CompanySettings::roleChain()). */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $commercialRole = null;

    #[ORM\PrePersist]
    public function setInitialTimestamps(): void
    {
        $now = new \DateTimeImmutable();
        $this->dateOfCreation ??= $now;
        $this->dateOfChange ??= $now;
    }

    #[ORM\PreUpdate]
    public function refreshChangeTimestamp(): void { $this->dateOfChange = new \DateTimeImmutable(); }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(string $v): static { $this->email = $v; return $this; }

    public function getUserIdentifier(): string { return (string) $this->email; }

    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';
        return array_unique($roles);
    }

    public function setRoles(array $roles): static { $this->roles = $roles; return $this; }

    public function getPassword(): ?string { return $this->password; }
    public function setPassword(string $v): static { $this->password = $v; return $this; }

    public function getName(): ?string { return $this->name; }
    public function setName(?string $v): static { $this->name = $v; return $this; }

    public function isValid(): bool { return $this->valid; }
    public function setValid(bool $v): static { $this->valid = $v; return $this; }

    public function getDateOfCreation(): ?\DateTimeInterface { return $this->dateOfCreation; }
    public function getDateOfChange(): ?\DateTimeInterface { return $this->dateOfChange; }

    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(?Company $v): static { $this->company = $v; return $this; }
    public function getCommercialRole(): ?string { return $this->commercialRole; }
    public function setCommercialRole(?string $v): static { $this->commercialRole = $v; return $this; }

    public function eraseCredentials(): void
    {
        // sem dados sensíveis temporários
    }

    public function __toString(): string { return $this->email ?? sprintf('User #%d', $this->id ?? 0); }
}
