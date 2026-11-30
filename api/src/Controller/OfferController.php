<?php

namespace App\Controller;

use App\Entity\Offer;
use App\Pricing\OfferService;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ofertas estruturadas: listagem, detalhe, rascunho (salvamento parcial), ativar, desativar e copiar. */
class OfferController extends ApiController
{
    public function __construct(
        CurrentCompany $scope,
        private readonly OfferService $offers,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct($scope);
    }

    #[Route('/api/offers', name: 'offers', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $company = $this->company($request);
        return new JsonResponse(array_map(static fn (Offer $o) => [
            'id' => $o->getId(), 'name' => $o->getName(), 'season' => $o->getSeason(), 'culture' => $o->getCulture(),
            'validFrom' => self::d($o->getValidFrom()), 'validTo' => self::d($o->getValidTo()), 'status' => $o->getStatus(),
            'items' => $o->getItems()->count(), 'priceList' => $o->getPriceList()?->getName(),
        ], $this->em->getRepository(Offer::class)->findBy(['company' => $company, 'valid' => true], ['id' => 'DESC'])));
    }

    #[Route('/api/offers/{id}', name: 'offer', methods: ['GET'])]
    public function get(int $id, Request $request): JsonResponse
    {
        $offer = $this->owned($this->em->find(Offer::class, $id), $this->company($request));
        return new JsonResponse($this->offers->serialize($offer) + ['problemsToActivate' => $offer->isEditable() ? $this->offers->problemsToActivate($offer) : []]);
    }

    #[Route('/api/offers', name: 'offer_create', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function create(Request $request): JsonResponse
    {
        $offer = $this->offers->saveDraft($this->company($request), $this->body($request));
        return new JsonResponse($this->offers->serialize($offer), 201);
    }

    #[Route('/api/offers/{id}', name: 'offer_update', methods: ['PUT'])]
    #[IsGranted('ROLE_PRICING')]
    public function update(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $offer = $this->offers->saveDraft($company, $this->body($request), $this->owned($this->em->find(Offer::class, $id), $company));
        return new JsonResponse($this->offers->serialize($offer));
    }

    #[Route('/api/offers/{id}/ativar', name: 'offer_activate', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function activate(int $id, Request $request): JsonResponse
    {
        $this->offers->activate($this->owned($this->em->find(Offer::class, $id), $this->company($request)));
        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/offers/{id}/desativar', name: 'offer_deactivate', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function deactivate(int $id, Request $request): JsonResponse
    {
        $this->offers->deactivate($this->owned($this->em->find(Offer::class, $id), $this->company($request)));
        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/offers/{id}/copiar', name: 'offer_copy', methods: ['POST'])]
    #[IsGranted('ROLE_PRICING')]
    public function copy(int $id, Request $request): JsonResponse
    {
        $copy = $this->offers->copy($this->owned($this->em->find(Offer::class, $id), $this->company($request)));
        return new JsonResponse(['id' => $copy->getId()], 201);
    }
}
