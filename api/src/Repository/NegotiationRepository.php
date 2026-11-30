<?php

namespace App\Repository;

use App\Entity\Company;
use App\Entity\Negotiation;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Negotiation> */
class NegotiationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Negotiation::class);
    }

    /**
     * Histórico: comercial vê só a própria carteira (`$onlyOwnedBy`); pricing/admin veem tudo.
     *
     * @return list<Negotiation>
     */
    public function historico(Company $company, ?User $onlyOwnedBy = null, ?string $status = null, int $limit = 200): array
    {
        $qb = $this->createQueryBuilder('n')->join('n.client', 'c')
            ->where('n.company = :co AND n.valid = true')->setParameter('co', $company)
            ->orderBy('n.id', 'DESC')->setMaxResults($limit);
        if ($onlyOwnedBy) {
            $qb->andWhere('c.owner = :u OR n.createdBy = :u')->setParameter('u', $onlyOwnedBy);
        }
        if ($status) {
            $qb->andWhere('n.status = :st')->setParameter('st', $status);
        }
        return $qb->getQuery()->getResult();
    }

    /** Negociações em aberto para o reprocessamento diário. @return iterable<Negotiation> */
    public function emNegociacao(): iterable
    {
        return $this->createQueryBuilder('n')
            ->where('n.status = :s AND n.valid = true')->setParameter('s', Negotiation::STATUS_EM_NEGOCIACAO)
            ->getQuery()->toIterable();
    }
}
