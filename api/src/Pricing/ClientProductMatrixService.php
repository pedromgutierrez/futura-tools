<?php

namespace App\Pricing;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\User;
use App\Repository\ClientProductMatrixEntryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Manutenção APPEND-ONLY da matriz cliente × produto (regras 1 e 2 do Odin).
 *
 * Nunca edita: cria uma linha nova e encerra a vigência da anterior da mesma chave
 * (safra + segmento + classe) em D-1 do início da nova. Linha programada (futura) pode ser
 * cancelada; linha ativa não — substitui-se.
 */
final class ClientProductMatrixService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientProductMatrixEntryRepository $repo,
    ) {
    }

    /** @param array<string, mixed> $values formato do motor (maxAdjustmentPct, amiPct{…}, …) */
    public function adicionar(Company $company, User $by, string $season, string $segment, string $productClass, \DateTimeImmutable $validFrom, array $values): ClientProductMatrixEntry
    {
        $validFrom = $validFrom->setTime(0, 0);
        $dayBefore = $validFrom->modify('-1 day');
        foreach ($this->repo->abertasDaChave($company, $season, $segment, $productClass) as $old) {
            if ($old->getValidFrom() >= $validFrom) {
                // Programada para o mesmo dia ou depois: a nova a substitui.
                $old->cancel();
            } elseif ($old->getValidTo() === null || $old->getValidTo() >= $validFrom) {
                $old->setValidTo($dayBefore);
            }
        }
        $e = (new ClientProductMatrixEntry())
            ->setCompany($company)->setSeason($season)->setSegment($segment)->setProductClass($productClass)
            ->setValidFrom($validFrom)->setCreatedBy($by)
            ->applyValues($values);
        $this->em->persist($e);
        $this->em->flush();
        return $e;
    }

    public function cancelar(ClientProductMatrixEntry $e, \DateTimeImmutable $today): void
    {
        if ($e->statusOn($today) !== ClientProductMatrixEntry::STATUS_PROGRAMADA) {
            throw new \DomainException('Só é possível cancelar uma configuração programada (futura).');
        }
        $e->cancel();
        $this->em->flush();
    }
}
