<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\CollectiveAdjustmentRequest;
use App\Entity\Negotiation;
use App\Entity\Offer;
use App\Entity\PriceList;
use App\Pricing\FluxoAprovacao;
use App\Pricing\NegotiationCalculator;
use App\Repository\NegotiationRepository;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Negociações (Histórico do Odin) + pedido/decisão de EXCEÇÃO à alçada (spec v2 §7).
 *
 * Exceção: o consultor pede um % adicional abaixo do próprio piso, com justificativa; decide quem
 * está ACIMA dele na hierarquia comercial da empresa, até o teto de exceção do próprio papel.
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
        $company = $this->company($request);
        $n = $this->owned($this->em->find(Negotiation::class, $id), $company);
        $result = $n->getResult();
        $excecoes = array_map(fn (CollectiveAdjustmentRequest $r) => $this->exception($r),
            $this->em->getRepository(CollectiveAdjustmentRequest::class)->findBy(['negotiation' => $n], ['id' => 'DESC']));
        return new JsonResponse($this->summary($n) + [
            'request' => $this->calc->requestOf($n),
            'result' => $this->scope->seesCost() || !$result ? $result : NegotiationCalculator::redact($result),
            'exceptionRequests' => $excecoes,
            'fluxo' => $result ? $this->fluxo($n, $company, $excecoes[0] ?? null) : null,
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
        } else {
            $n = (new Negotiation())->setCompany($company)->setCreatedBy($this->scope->user());
        }
        $result = $this->calc->calculate($company, $n->getCreatedBy(), $req, null, $n->getApprovedExceptionPct());

        $n->setClient($this->em->find(Client::class, (int) $req['clientId']))
            ->setOffer(!empty($req['offerId']) ? $this->em->find(Offer::class, (int) $req['offerId']) : null)
            ->setPriceList($this->em->find(PriceList::class, (int) $result['context']['priceList']['id']))
            ->setSeason($result['context']['season'])->setCulture($result['context']['culture'])
            ->setCurrency($result['context']['priceList']['currency'])
            ->setPayment($result['context']['payment'])->setDueDate(new \DateTimeImmutable($result['context']['dueDate']))
            ->setChannel($result['context']['channel'])
            ->setArea(isset($req['area']) && $req['area'] !== '' && $req['area'] !== null ? (float) $req['area'] : null)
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

    /**
     * FECHAR o pedido: recalcula com as condições de hoje e, se não houver pendência (nada a corrigir
     * e desconto dentro da alçada ou coberto por exceção aprovada), trava o preço: status ENVIADA,
     * fora do recálculo noturno. Quando houver ERP, é daqui que o pedido sai.
     */
    #[Route('/api/negotiations/{id}/fechar', name: 'negotiation_close', methods: ['POST'])]
    public function close(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $n = $this->owned($this->em->find(Negotiation::class, $id), $company);
        if (!$n->isEditable()) {
            return new JsonResponse(['erro' => 'Só uma negociação em aberto pode ser fechada.'], 422);
        }
        $result = $this->calc->recalculate($n);
        $n->setResult($result);
        $fluxo = $this->fluxo($n, $company, null);
        if (!$fluxo['podeFechar']) {
            $this->em->flush();
            return new JsonResponse(['erro' => 'Ainda não dá para fechar: ' . implode(' ', array_merge($fluxo['corrigir'], $fluxo['motivos'])), 'fluxo' => $fluxo], 422);
        }
        $u = $this->scope->user();
        $result['fechamento'] = ['by' => $u->getName() ?: $u->getEmail(), 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM)];
        $n->setResult($result)->setStatus(Negotiation::STATUS_ENVIADA);
        $this->em->flush();
        return new JsonResponse(['id' => $n->getId(), 'status' => $n->getStatus(), 'fluxo' => $this->fluxo($n, $company, null)]);
    }

    /** @param array<string, mixed>|null $excecao último pedido de exceção (formato de exception()) */
    private function fluxo(Negotiation $n, \App\Entity\Company $company, ?array $excecao): array
    {
        $cfg = $company->settings();
        return FluxoAprovacao::montar($n->getResult(), $cfg->toArray()['roles'], $n->getCreatedBy()?->getCommercialRole(),
            $n->getStatus(), $excecao, $n->getResult()['fechamento'] ?? null);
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
        $req['items'] = array_map(static fn ($i) => ['code' => $i['code']], $req['items']);
        unset($req['negotiatedTotal']);
        return new JsonResponse(['request' => $req]);
    }

    /** Consultor pede EXCEÇÃO (%) à alçada — substitui a senha diária da planilha. */
    #[Route('/api/negotiations/{id}/excecao', name: 'negotiation_exception', methods: ['POST'])]
    public function requestException(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $n = $this->owned($this->em->find(Negotiation::class, $id), $company);
        $p = $this->body($request);
        if (!$n->isEditable()) {
            return new JsonResponse(['erro' => 'Exceção só para negociação em aberto.'], 422);
        }
        if ($n->getOffer()?->isNoExtraAutonomy()) {
            return new JsonResponse(['erro' => 'Esta oferta não admite autonomia adicional nem exceção.'], 422);
        }
        $pct = (float) ($p['pct'] ?? 0);
        if ($pct <= 0 || !trim((string) ($p['justificativa'] ?? ''))) {
            return new JsonResponse(['erro' => 'Informe o % pedido e a justificativa.'], 422);
        }
        $cfg = $company->settings();
        $myLevel = $cfg->roleLevel($this->scope->user()->getCommercialRole());
        if ($myLevel >= \count($cfg->roleChain()) - 1) {
            return new JsonResponse(['erro' => 'Não há nível acima do seu na hierarquia para aprovar.'], 422);
        }
        $r = (new CollectiveAdjustmentRequest())->setNegotiation($n)->setRequestedBy($this->scope->user())
            ->setRequestedPct($pct)->setJustification($p['justificativa']);
        $n->setStatus(Negotiation::STATUS_AGUARDANDO_AJUSTE);
        $this->em->persist($r);
        $this->em->flush();
        return new JsonResponse(['id' => $r->getId()], 201);
    }

    /** Pedidos de exceção que o usuário pode decidir (de quem está abaixo dele na hierarquia). */
    #[Route('/api/excecoes', name: 'exceptions', methods: ['GET'])]
    public function exceptions(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $rows = $this->em->createQuery(
            'SELECT r FROM App\Entity\CollectiveAdjustmentRequest r JOIN r.negotiation n WHERE n.company = :c AND r.status = :s ORDER BY r.id DESC')
            ->setParameter('c', $company)->setParameter('s', $request->query->get('status', CollectiveAdjustmentRequest::STATUS_PENDENTE))
            ->getResult();
        $rows = array_values(array_filter($rows, fn (CollectiveAdjustmentRequest $r) => $this->canDecide($r, $company)));
        return new JsonResponse(array_map(fn ($r) => $this->exception($r, $company) + ['negotiation' => $this->summary($r->getNegotiation())], $rows));
    }

    /** Body: {aprovar: bool, pct?: number, motivo?: string}. Aprovado vale no recálculo seguinte. */
    #[Route('/api/excecoes/{id}/decidir', name: 'exception_decide', methods: ['POST'])]
    public function decide(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        $r = $this->em->find(CollectiveAdjustmentRequest::class, $id);
        $this->owned($r?->getNegotiation(), $company);
        if (!$this->canDecide($r, $company)) {
            return new JsonResponse(['erro' => 'Só quem está acima do solicitante na hierarquia pode decidir esta exceção.'], 403);
        }
        $p = $this->body($request);
        $approve = (bool) ($p['aprovar'] ?? false);
        $pct = isset($p['pct']) && $p['pct'] !== '' ? (float) $p['pct'] : $r->getRequestedPct();
        $cap = $this->decisionCap($company);
        if ($approve && $pct > $cap + 1e-9) {
            return new JsonResponse(['erro' => sprintf('Acima do seu teto de exceção (%.2f%%). Aprove até o teto ou deixe para um nível acima.', $cap)], 422);
        }
        $r->decide($this->scope->user(), $approve, $pct, $p['motivo'] ?? null);
        $n = $r->getNegotiation();
        if ($r->getStatus() === CollectiveAdjustmentRequest::STATUS_APROVADO) {
            $n->setApprovedExceptionPct((float) $r->getApprovedPct());
        }
        $n->setStatus(Negotiation::STATUS_EM_NEGOCIACAO);
        $n->setResult($this->calc->recalculate($n));
        $this->em->flush();
        return new JsonResponse($this->exception($r, $company));
    }

    /** Admin do hub decide qualquer uma; senão, só quem está acima do solicitante na cadeia. */
    private function canDecide(CollectiveAdjustmentRequest $r, \App\Entity\Company $company): bool
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }
        $cfg = $company->settings();
        $me = $cfg->roleLevel($this->scope->user()->getCommercialRole());
        return $me >= 0 && $me > $cfg->roleLevel($r->getRequestedBy()?->getCommercialRole())
            && $r->getRequestedBy()?->getId() !== $this->scope->user()->getId();
    }

    private function decisionCap(\App\Entity\Company $company): float
    {
        return $this->isGranted('ROLE_ADMIN') ? INF : $company->settings()->exceptionCapPct($this->scope->user()->getCommercialRole());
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
            'approvedExceptionPct' => $n->getApprovedExceptionPct(),
            'status' => $n->getStatus(),
            'createdBy' => $n->getCreatedBy()?->getName() ?? $n->getCreatedBy()?->getEmail(),
            'createdAt' => $n->getDateOfCreation()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function exception(CollectiveAdjustmentRequest $r, ?\App\Entity\Company $company = null): array
    {
        $cfg = $company?->settings();
        return [
            'id' => $r->getId(), 'requestedPct' => $r->getRequestedPct(), 'approvedPct' => $r->getApprovedPct(),
            'requestedByRole' => $cfg?->roleName($r->getRequestedBy()?->getCommercialRole()),
            'myCapPct' => $company && is_finite($this->decisionCap($company)) ? $this->decisionCap($company) : null,
            'status' => $r->getStatus(), 'justification' => $r->getJustification(), 'decisionReason' => $r->getDecisionReason(),
            'requestedBy' => $r->getRequestedBy()?->getEmail(), 'decidedBy' => $r->getDecidedBy()?->getEmail(),
            'decidedAt' => $r->getDecidedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
