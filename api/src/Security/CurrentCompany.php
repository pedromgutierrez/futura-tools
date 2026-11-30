<?php

namespace App\Security;

use App\Entity\Company;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Escopo de empresa (tenant) da requisição — equivalente ao XagroScope da Workflow.
 *
 * Usuário de empresa enxerga só a própria. Operador do hub (sem empresa, ROLE_ADMIN) escolhe a
 * empresa pelo header `X-Zeus-Company` (id ou slug).
 */
final class CurrentCompany
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function user(): User
    {
        $u = $this->security->getUser();
        if (!$u instanceof User) {
            throw new AccessDeniedHttpException('Usuário não autenticado.');
        }
        return $u;
    }

    public function get(?string $requested = null): Company
    {
        $u = $this->user();
        if ($u->getCompany()) {
            return $u->getCompany();
        }
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedHttpException('Usuário sem empresa vinculada.');
        }
        $repo = $this->em->getRepository(Company::class);
        $c = $requested ? ($repo->find((int) $requested) ?? $repo->findOneBy(['slug' => $requested])) : $repo->findOneBy(['valid' => true], ['id' => 'ASC']);
        if (!$c) {
            throw new AccessDeniedHttpException('Empresa não encontrada.');
        }
        return $c;
    }

    /** Pricing e admin veem preço de lista/cliente, custo e margem (regra do Odin). */
    public function seesCost(): bool
    {
        return $this->security->isGranted('ROLE_PRICING') || $this->security->isGranted('ROLE_ADMIN');
    }
}
