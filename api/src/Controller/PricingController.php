<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\FinancialTerm;
use App\Entity\Offer;
use App\Entity\PriceList;
use App\Entity\CollectiveAdjustmentRequest;
use App\Entity\Negotiation;
use App\Pricing\FluxoAprovacao;
use App\Pricing\NegotiationCalculator;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Simulador de vendas — o coração da tela de Negociação. Cada edição do consultor (volume,
 * vencimento, modalidade, total negociado) chama /simulate e a tela redesenha com o resultado.
 * Nada é gravado aqui; salvar é em /api/negotiations.
 */
class PricingController extends ApiController
{
    public function __construct(
        CurrentCompany $scope,
        private readonly NegotiationCalculator $calc,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct($scope);
    }

    #[Route('/api/pricing/simulate', name: 'pricing_simulate', methods: ['POST'])]
    public function simulate(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $body = $this->body($request);
        // Editando uma negociação salva: calcula como ela (quem criou, exceção aprovada) e mostra o
        // caminho de aprovação com a situação dela; proposta nova = sem situação ainda.
        $n = !empty($body['negotiationId']) ? $this->owned($this->em->find(Negotiation::class, (int) $body['negotiationId']), $company) : null;
        $result = $n
            ? $this->calc->calculate($company, $n->getCreatedBy(), $body, null, $n->getApprovedExceptionPct())
            : $this->calc->calculate($company, $this->scope->user(), $body);
        $excecao = null;
        if ($n) {
            $r = $this->em->getRepository(CollectiveAdjustmentRequest::class)->findOneBy(['negotiation' => $n], ['id' => 'DESC']);
            $excecao = $r ? ['status' => $r->getStatus(), 'requestedPct' => $r->getRequestedPct(), 'decidedBy' => $r->getDecidedBy()?->getEmail()] : null;
        }
        $fluxo = FluxoAprovacao::montar($result, $company->settings()->toArray()['roles'],
            ($n?->getCreatedBy() ?? $this->scope->user())->getCommercialRole(), $n?->getStatus(), $excecao, $n?->getResult()['fechamento'] ?? null);
        return new JsonResponse(($this->scope->seesCost() ? $result : NegotiationCalculator::redact($result)) + ['fluxo' => $fluxo]);
    }

    /**
     * Dados da tela "Configuração de manejo" para um cliente: safras/culturas com área, ofertas
     * disponíveis (só regional e modalidade compatíveis), listas de preço vigentes e vencimentos.
     */
    #[Route('/api/pricing/manejo/{clientId}', name: 'pricing_manejo', methods: ['GET'])]
    public function manejo(int $clientId, Request $request): JsonResponse
    {
        $company = $this->company($request);
        /** @var Client $client */
        $client = $this->owned($this->em->find(Client::class, $clientId), $company);
        $today = new \DateTimeImmutable('today');

        $areas = [];
        foreach ($client->getCropAreas() as $a) {
            $areas[$a->getSeason()][$a->getCulture()] = ($areas[$a->getSeason()][$a->getCulture()] ?? 0) + $a->getAreaHa();
        }
        $offers = [];
        foreach ($this->em->getRepository(Offer::class)->findBy(['company' => $company, 'status' => Offer::STATUS_ATIVA, 'valid' => true]) as $o) {
            if (!$o->isAvailableOn($today)) {
                continue;
            }
            $regionalOk = !$o->getRegionals() || !$client->getRegional() || \in_array($client->getRegional(), $o->getRegionals(), true);
            $offers[] = [
                'id' => $o->getId(), 'name' => $o->getName(), 'season' => $o->getSeason(), 'culture' => $o->getCulture(),
                'validTo' => self::d($o->getValidTo()), 'paymentModalities' => $o->getPaymentModalities(),
                'priceListId' => $o->getPriceList()?->getId(),
                'channels' => $o->getChannels(),
                'restrictions' => $o->restrictions(),
                'enabled' => $regionalOk,
                'disabledReason' => $regionalOk ? null : 'Oferta não configurada para a regional do cliente',
            ];
        }
        $lists = array_values(array_map(static fn (PriceList $l) => [
            'id' => $l->getId(), 'name' => $l->getName(), 'kind' => $l->getKind(), 'season' => $l->getSeason(),
            'currency' => $l->getCurrency(), 'paymentModalities' => $l->getPaymentModalities(), 'channels' => $l->getChannels(),
        ], array_filter(
            $this->em->getRepository(PriceList::class)->findBy(['company' => $company, 'valid' => true]),
            static fn (PriceList $l) => $l->isAvailableOn($today),
        )));
        $terms = array_map(static fn (FinancialTerm $t) => [
            'season' => $t->getSeason(), 'culture' => $t->getCulture(), 'currency' => $t->getCurrency(),
            'interestStartDate' => self::d($t->getInterestStartDate()), 'maxDueDate' => self::d($t->getMaxDueDate()),
            'monthlyInterestPct' => $t->getMonthlyInterestPct(),
        ], $this->em->getRepository(FinancialTerm::class)->findBy(['company' => $company, 'valid' => true]));

        $cfg = $company->settings();
        // Sem cultura (tintas): os períodos negociáveis vêm das listas de preço vigentes, não da área do CRM.
        $periods = array_values(array_unique(array_column($lists, 'season')));
        rsort($periods);

        return new JsonResponse([
            'client' => ['id' => $client->getId(), 'name' => $client->getName(), 'segment' => $client->getSegment(),
                'segmentSource' => $client->getSegmentSource(), 'regional' => $client->getRegional(), 'state' => $client->getState(),
                'city' => $client->getCity(), 'volume12m' => $client->getVolume12m(),
                'channel' => $client->getChannel(), 'erpCode' => $client->getErpCode(), 'purchaseStatus' => $client->getPurchaseStatus(),
                'storeType' => $client->getStoreType(), 'porte' => $client->getPorte()],
            'requireCulture' => $cfg->requiresCulture(),
            'periodLabel' => $cfg->periodLabel(),
            'segmentationBasis' => $cfg->segmentationBasis(),
            'periods' => $periods,
            'channels' => $cfg->toArray()['channels'],
            'areas' => $areas,
            'offers' => $offers,
            'priceLists' => $lists,
            'financialTerms' => $terms,
            'seesCost' => $this->scope->seesCost(),
        ]);
    }
}
