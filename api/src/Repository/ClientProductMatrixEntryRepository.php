<?php

namespace App\Repository;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ClientProductMatrixEntry> */
class ClientProductMatrixEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClientProductMatrixEntry::class);
    }

    /**
     * Linhas VIGENTES no dia (não canceladas, início ≤ dia, fim nulo ou ≥ dia) — uma por chave.
     *
     * @return list<ClientProductMatrixEntry>
     */
    public function vigentes(Company $company, string $season, \DateTimeImmutable $day): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.company = :c AND m.season = :s AND m.cancelledAt IS NULL')
            ->andWhere('m.validFrom <= :d AND (m.validTo IS NULL OR m.validTo >= :d)')
            ->setParameter('c', $company)->setParameter('s', $season)->setParameter('d', $day->setTime(0, 0))
            ->orderBy('m.segment')->addOrderBy('m.productClass')->addOrderBy('m.channel')
            ->getQuery()->getResult();
    }

    /** Linhas da mesma chave ainda abertas (sem fim ou com fim após o início da nova). @return list<ClientProductMatrixEntry> */
    public function abertasDaChave(Company $company, string $season, string $segment, string $productClass, ?string $channel = null): array
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.company = :c AND m.season = :s AND m.segment = :seg AND m.productClass = :cls AND m.cancelledAt IS NULL')
            ->setParameter('c', $company)->setParameter('s', $season)->setParameter('seg', $segment)->setParameter('cls', $productClass)
            ->orderBy('m.validFrom', 'DESC');
        $channel === null
            ? $qb->andWhere('m.channel IS NULL')
            : $qb->andWhere('m.channel = :ch')->setParameter('ch', $channel);
        return $qb->getQuery()->getResult();
    }

    /** Histórico completo (auditoria) da safra. @return list<ClientProductMatrixEntry> */
    public function historico(Company $company, string $season): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.company = :c AND m.season = :s')
            ->setParameter('c', $company)->setParameter('s', $season)
            ->orderBy('m.segment')->addOrderBy('m.productClass')->addOrderBy('m.validFrom', 'DESC')
            ->getQuery()->getResult();
    }
}
