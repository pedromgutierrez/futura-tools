<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\CollectiveAdjustmentRequest;
use App\Entity\Negotiation;
use App\Entity\Offer;
use App\Entity\PriceList;
use App\Pricing\NegotiationCalculator;
use App\Repository\NegotiationRepository;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Negociações (Histórico do Odin) + pedido/decisão de ajuste coletivo à alçada.
 *
 * Salvar recalcula no servidor (o resultado gravado é sempre o do motor, nunca o que a tela mandou).
 */
class NegotiationController extends ApiController
{
    public function __construct(
        CurrentCompany $scope,
        private readonly NegotiationCalculator $calc,
        private readonly NegotiationRepository $repo,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct($scope);
    }

    #[Route('/api/negotiations', name: 'negotiations', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $onlyMine = $this->scope->seesCost() ? null : $this->scope->user();
        return new JsonResponse(array_map(fn (Negotiation $n) => $this->summary($n),
            $this->repo->historico($company, $onlyMine, $request->query->get('status'))));
    }

    #[Route('/api/negotiations/{id}', name: 'negotiation', methods: ['GET'])]
    public function get(int $id, Request $request): JsonResponse
    {
        $n = $this->owned($this->em->find(Negotiation::class, $id), $this->company($request));
        $result = $n->getResult();
        return new JsonResponse($this->summary($n) + [
            'request' => $this->calc->requestOf($n),
            'result' => $this->scope->seesCost() || !$result ? $result : NegotiationCalculator::redact($result),
            'adjustmentRequests' => array_map(fn (CollectiveAdjustmentRequest $r) => $this->adjustment($r),
                $this->em->getRepository(CollectiveAdjustmentRequest::class)->findBy(['negotiation' => $n], ['id' => 'DESC'])),
        ]);
    }

    /** Cria (sem id) ou atualiza uma negociação EM_NEGOCIACAO a partir da mesma requisição do simulador. */
    #[Route('/api/negotiations', name: 'negotiation_create', methods: ['POST'])]
    #[Route('/api/negotiations/{id}', name: 'negotiation_update', methods: ['PUT'])]
    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $company = $this->company($request);
        $req = $this->body($request);
        if ($id) {
            $n = $this->owned($this->em->find(Negotiation::class, $id), $company);
            if (!$n->isEditable()) {
                return new JsonResponse(['erro' => 'Negociação não está em negociação — somente leitura.'], 422);
            }
            $req['approvedCollectiveAdjustmentPct'] = $n->getApprovedCollectiveAdjustmentPct();
        } else {
            $n = (new Negotiation())->setCompany($company)->setCreatedBy($this->scope->user());
            $req['approvedCollectiveAdjustmentPct'] = 0;
        }
        $result = $this->calc->calculate($company, $n->getCreatedBy(), $req);

        $n->setClient($this->em->find(Client::class, (int) $req['clientId']))
            ->setOffer(!empty($req['offerId']) ? $this->em->find(Offer::class, (int) $req['offerId']) : null)
            ->setPriceList($this->em->find(PriceList::class, (int) $result['context']['priceList']['id']))
            ->setSeason($result['context']['season'])->setCulture($result['context']['culture'])
            ->setCurrency($result['context']['priceList']['currency'])
            ->setPayment($result['context']['payment'])->setDueDate(new \DateTimeImmutable($result['context']['dueDate']))
            ->setMode($result['context']['mode'])
            ->setInputs(array_merge(
                array_map(static fn ($i) => $i + ['kind' => 'OFERTA'], $req['items'] ?? []),
                array_map(static fn ($i) => $i + ['kind' => 'VT'], $req['transactional'] ?? []),
            ))
            ->setNegotiatedTotal(isset($req['negotiatedTotal']) ? (float) $req['negotiatedTotal'] : null)
            ->setResult($result);
        $this->em->persist($n);
        $this->em->flush();
        return new JsonResponse(['id' => $n->getId(), 'status' => $n->getStatus()], $id ? 200 : 201);
    }

    /** Só "em negociação" pode ser marcada como perdida (regra do Odin). */
    #[Route('/api/negotiations/{id}/perdida', name: 'negotiation_lost', methods: ['POST'])]
    public function lost(int $id, Request $request): JsonResponse
    {
        $n = $this->owned($this->em->find(Negotiation::class, $id), $this->company($request));
        if (!$n->isEditable()) {
            return new JsonResponse(['erro' => 'Apenas negociações em negociação podem ser marcadas como perdidas.'], 422);
        }
        $n->setStatus(Negotiation::STATUS_PERDIDA)->setLostReason($this->body($request)['motivo'] ?? null);
        $this->em->flush();
        return new JsonResponse(['ok' => true]);
    }

    /**
     * Duplicar (Odin): disponível em qualquer status, exceto oferta inválida. Itens de oferta são
     * copiados SEM volume (variam com a área); itens de VT vêm com volume. Sem vínculo com a original.
     */
    #[Route('/api/negotiations/{id}/duplicar', name: 'negotiation_duplicate', methods: ['POST'])]
    public function duplicate(int $id, Request $request): JsonResponse
    {
        $o = $this->owned($this->em->find(Negotiation::class, $id), $this->company($request));
        if ($o->getStatus() === Negotiation::STATUS_OFERTA_INVALIDA) {
            return new JsonResponse(['erro' => 'Negociação com oferta inválida não pode ser duplicada.'], 422);
        }
        $req = $this->calc->requestOf($o);
        $req['items'] = array_map(static fn ($i) => ['slot' => $i['slot']], $req['items']);
        unset($req['negotiatedTotal']);
        return new JsonResponse(['request' => $req]);
    }

    /** Consultor pede ajuste coletivo (%) à alçada — substitui a senha diária da planilha. */
    #[Route('/api/negotiations/{id}/ajuste-coletivo', name: 'negotiation_adjustment', methods: ['POST'])]
    public function requestAdjustment(int $id, Request $request): JsonResponse
    {
        $n = $this->owned($this->em->find(Negotiation::class, $id), $this->company($request));
        $p = $this->body($request);
        if (!$n->isEditable() || $n->getMode() !== 'COLETIVO') {
            return new JsonResponse(['erro' => 'Ajuste coletivo só para negociação em aberto no modo coletivo.'], 422);
        }
        $r = (new CollectiveAdjustmentRequest())->setNegotiation($n)->setRequestedBy($this->scope->user())
            ->setRequestedPct((float) ($p['pct'] ?? 0))->setJustification($p['justificativa'] ?? null);
        $n->setStatus(Negotiation::STATUS_AGUARDANDO_AJUSTE);
        $this->em->persist($r);
        $this->em->flush();
        return new JsonResponse(['id' => $r->getId()], 201);
    }

    #[Route('/api/ajustes', name: 'adjustments', methods: ['GET'])]
    #[IsGranted('ROLE_APROVADOR')]
    public function adjustments(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $rows = $this->em->createQuery(
            'SELECT r FROM App\Entity\CollectiveAdjustmentRequest r JOIN r.negotiation n WHERE n.company = :c AND r.status = :s ORDER BY r.id DESC')
            ->setParameter('c', $company)->setParameter('s', $request->query->get('status', CollectiveAdjustmentRequest::STATUS_PENDENTE))
            ->getResult();
        return new JsonResponse(array_map(fn ($r) => $this->adjustment($r) + ['negotiation' => $this->summary($r->getNegotiation())], $rows));
    }

    /** Body: {aprovar: bool, pct?: number, motivo?: string}. Aprovado vale no recálculo seguinte. */
    #[Route('/api/ajustes/{id}/decidir', name: 'adjustment_decide', methods: ['POST'])]
    #[IsGranted('ROLE_APROVADOR')]
    public function decide(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $r = $this->em->find(CollectiveAdjustmentRequest::class, $id);
        $this->owned($r?->getNegotiation(), $company);
        $p = $this->body($request);
        $r->decide($this->scope->user(), (bool) ($p['aprovar'] ?? false), isset($p['pct']) ? (float) $p['pct'] : null, $p['motivo'] ?? null);
        $n = $r->getNegotiation();
        if ($r->getStatus() === CollectiveAdjustmentRequest::STATUS_APROVADO) {
            $n->setApprovedCollectiveAdjustmentPct((float) $r->getApprovedPct());
        }
        $n->setStatus(Negotiation::STATUS_EM_NEGOCIACAO);
        $n->setResult($this->calc->recalculate($n));
        $this->em->flush();
        return new JsonResponse($this->adjustment($r));
    }

    private function summary(Negotiation $n): array
    {
        $t = $n->getResult()['totals'] ?? [];
        return [
            'id' => $n->getId(),
            'client' => ['id' => $n->getClient()->getId(), 'name' => $n->getClient()->getName(), 'owner' => $n->getClient()->getOwner()?->getName()],
            'season' => $n->getSeason(), 'culture' => $n->getCulture(),
            'kind' => $n->kind(), 'offer' => $n->getOffer()?->getName(),
            'payment' => $n->getPayment(), 'currency' => $n->getCurrency(), 'dueDate' => self::d($n->getDueDate()),
            'negotiatedTotal' => $t['negotiated'] ?? null,
            'status' => $n->getStatus(),
            'createdBy' => $n->getCreatedBy()?->getName() ?? $n->getCreatedBy()?->getEmail(),
            'createdAt' => $n->getDateOfCreation()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function adjustment(CollectiveAdjustmentRequest $r): array
    {
        return [
            'id' => $r->getId(), 'requestedPct' => $r->getRequestedPct(), 'approvedPct' => $r->getApprovedPct(),
            'status' => $r->getStatus(), 'justification' => $r->getJustification(), 'decisionReason' => $r->getDecisionReason(),
            'requestedBy' => $r->getRequestedBy()?->getEmail(), 'decidedBy' => $r->getDecidedBy()?->getEmail(),
            'decidedAt' => $r->getDecidedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
