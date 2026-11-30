<?php

namespace App\Controller;

use App\Entity\ClientProductMatrixEntry;
use App\Pricing\ClientProductMatrixService;
use App\Repository\ClientProductMatrixEntryRepository;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Matriz cliente × produto — leitura (vigente ou histórico) e inclusão append-only (Pricing). */
class MatrixController extends ApiController
{
    public function __construct(
        CurrentCompany $scope,
        private readonly ClientProductMatrixEntryRepository $repo,
        private readonly ClientProductMatrixService $service,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct($scope);
    }

    #[Route('/api/matrix', name: 'matrix_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $season = (string) $request->query->get('season', '');
        $today = new \DateTimeImmutable('today');
        $rows = $request->query->getBoolean('historico')
            ? $this->repo->historico($company, $season)
            : $this->repo->vigentes($company, $season, $today);
        return new JsonResponse(array_map(static fn (ClientProductMatrixEntry $e) => $e->toEngine() + [
            'id' => $e->getId(),
            'season' => $e->getSeason(),
            'validFrom' => self::d($e->getValidFrom()),
            'validTo' => self::d($e->getValidTo()),
            'status' => $e->statusOn($today),
            'createdBy' => $e->getCreatedBy()?->getEmail(),
            'createdAt' => $e->getDateOfCreation()?->format(\DateTimeInterface::ATOM),
        ], $rows));
    }

    /** Body: {season, segment, productClass, channel?, validFrom, startAdjustmentPct, maxAdjustmentPct, roleAutonomyPct{…}, cashBenefitPct?}. */
    #[Route('/api/matrix', name: 'matrix_add', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function add(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $p = $this->body($request);
        foreach (['season', 'segment', 'productClass', 'validFrom'] as $k) {
            if (empty($p[$k])) {
                return new JsonResponse(['erro' => "Campo obrigatório: {$k}"], 422);
            }
        }
        $e = $this->service->adicionar($company, $this->scope->user(), $p['season'], $p['segment'], $p['productClass'], new \DateTimeImmutable($p['validFrom']), $p, $p['channel'] ?? null);
        return new JsonResponse(['id' => $e->getId()], 201);
    }

    #[Route('/api/matrix/{id}/cancelar', name: 'matrix_cancel', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function cancel(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $this->service->cancelar($this->owned($this->em->find(ClientProductMatrixEntry::class, $id), $company), new \DateTimeImmutable('today'));
        return new JsonResponse(['ok' => true]);
    }
}
