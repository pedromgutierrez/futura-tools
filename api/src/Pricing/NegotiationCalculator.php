<?php

namespace App\Pricing;

use App\Entity\Client;
use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\FinancialTerm;
use App\Entity\Negotiation;
use App\Entity\Offer;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\User;
use App\Pricing\Engine\ClientProductMatrix;
use App\Pricing\Engine\Negotiation as NegotiationRules;
use App\Pricing\Engine\OfferEngine;
use App\Pricing\Engine\PricingException;
use App\Repository\ClientProductMatrixEntryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ponte entre o banco e o motor: monta a entrada do motor a partir das entidades VIGENTES
 * (lista de preços, matriz cliente × produto, oferta, condição financeira, perfil do usuário,
 * área do cliente) e devolve o resultado completo da tela de negociação.
 *
 * Usado pelo simulador (cada edição na tela), pelo salvamento e pelo reprocessamento diário.
 *
 * Requisição (mesmo formato do JSON da API):
 *   clientId, offerId|null, priceListId?, season, culture, dueDate (Y-m-d), payment, mode?,
 *   areaByCulture? (sobrepõe a área do CRM — propriedades selecionadas),
 *   items?: [{slot, volume?, individualAdjustmentPct?}]             ← linhas da oferta
 *   transactional?: [{productId, volume, negotiatedPrice?}]           ← linhas VT
 *   negotiatedTotal?, approvedCollectiveAdjustmentPct?
 */
final class NegotiationCalculator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientProductMatrixEntryRepository $matrixRepo,
    ) {
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public function calculate(Company $company, User $user, array $req, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $client = $this->own($company, Client::class, $req['clientId'] ?? null, 'Cliente');
        $offer = !empty($req['offerId']) ? $this->own($company, Offer::class, $req['offerId'], 'Oferta') : null;
        $season = (string) ($req['season'] ?? $offer?->getSeason() ?? '');
        $culture = (string) ($req['culture'] ?? $offer?->getCulture() ?? '');
        $payment = (string) ($req['payment'] ?? 'A_PRAZO');
        $dueDate = (string) ($req['dueDate'] ?? '');
        if (!$season || !$culture || !$dueDate) {
            throw new PricingException('Informe safra, cultura e data de vencimento.');
        }

        $priceList = !empty($req['priceListId'])
            ? $this->own($company, PriceList::class, $req['priceListId'], 'Lista de preços')
            : ($offer?->getPriceList() ?? $this->em->getRepository(PriceList::class)->findOneBy(
                ['company' => $company, 'season' => $season, 'kind' => PriceList::KIND_PADRAO, 'valid' => true], ['id' => 'DESC']));
        if (!$priceList || !$priceList->isAvailableOn($today)) {
            throw new PricingException('Lista de preços indisponível — selecione outra lista para prosseguir.');
        }
        if ($priceList->getPaymentModalities() && !\in_array($payment, $priceList->getPaymentModalities(), true)) {
            throw new PricingException('Forma de pagamento não habilitada para esta lista de preços.');
        }

        $segment = $client->getSegment();
        if (!$segment) {
            throw new PricingException('Cliente sem segmento: cadastre a área plantada por cultura da safra (ou informe o segmento).');
        }
        $profile = $user->getPricingProfile();
        $userProfile = $profile ? $profile->toEngine() : ['name' => 'DN', 'amiGroup' => 'DN', 'maxIndividualAdjustmentSharePct' => 100.0];

        $term = $this->em->getRepository(FinancialTerm::class)->findOneBy(
            ['company' => $company, 'season' => $season, 'culture' => $culture, 'currency' => $priceList->getCurrency(), 'valid' => true]);
        if (!$term) {
            throw new PricingException("Sem condição financeira para {$culture} {$season} em {$priceList->getCurrency()}.");
        }
        if ($term->getMaxDueDate() && $dueDate > $term->getMaxDueDate()->format('Y-m-d') && $payment !== 'A_VISTA') {
            throw new PricingException('Prazo superior ao permitido para a cultura — ajuste o vencimento.');
        }

        $matrix = new ClientProductMatrix(array_map(
            static fn (ClientProductMatrixEntry $e) => $e->toEngine(),
            $this->matrixRepo->vigentes($company, $season, $today),
        ));
        $products = array_map(static fn (PriceListItem $i) => $i->toEngine(), $priceList->getItems()->toArray());
        $productsById = array_column($products, null, 'productId');

        $areas = $req['areaByCulture'] ?? $client->areaByCulture($season);
        $ctx = [
            'segment' => $segment,
            'user' => $userProfile,
            'mode' => (string) ($req['mode'] ?? ClientProductMatrix::COLETIVO),
            'payment' => $payment,
            'dueDate' => $dueDate,
            'financial' => $term->toEngine(),
            'areaByCultureGroup' => $areas,
            'approvedCollectiveAdjustmentPct' => (float) ($req['approvedCollectiveAdjustmentPct'] ?? 0),
            'capTotalDiscountAtMatrixMax' => $company->isCapTotalDiscountAtMatrixMax(),
        ];

        // ── Linhas da oferta
        $offerResult = null;
        $lines = [];
        if ($offer) {
            if (!$offer->isAvailableOn($today)) {
                throw new PricingException('Oferta fora do período de validade (oferta inválida).');
            }
            if ($offer->getPaymentModalities() && !\in_array($payment, $offer->getPaymentModalities(), true)) {
                throw new PricingException('Modalidade de pagamento não configurada nesta oferta.');
            }
            $offerResult = OfferEngine::price([
                'offer' => $offer->toEngine(),
                'products' => $products,
                'matrix' => $matrix,
                'context' => $ctx,
                'items' => $req['items'] ?? [],
            ]);
            $lines = NegotiationRules::linesFromOffer($offerResult, $products);
            // Dados de exibição por item (agrupamento por segmento, unidade, locomotiva).
            $offerItems = array_column($offer->toEngine()['items'], null, 'slot');
            $locomotives = [];
            foreach ($offer->getItems() as $oi) {
                $locomotives[$oi->getSlot()] = $oi->isLocomotive();
            }
            foreach ($offerResult['items'] as &$it) {
                $p = $it['productId'] ? $productsById[$it['productId']] : null;
                $it['portfolioSegment'] = $p['portfolioSegment'] ?? null;
                $it['unit'] = $p['unit'] ?? null;
                $it['packageMultiple'] = $p['packageMultiple'] ?? null;
                $it['dose'] = $offerItems[$it['slot']]['dose'] ?? null;
                $it['msObjectivePct'] = $offerItems[$it['slot']]['msObjectivePct'] ?? null;
                $it['locomotive'] = $locomotives[$it['slot']] ?? false;
            }
            unset($it);
        }

        // ── Linhas de venda transacional (VT)
        $seen = [];
        foreach ($req['transactional'] ?? [] as $t) {
            $pid = (string) $t['productId'];
            if (isset($seen[$pid])) {
                throw new PricingException('O mesmo produto não pode entrar duas vezes na venda transacional.');
            }
            $seen[$pid] = true;
            if (!isset($productsById[$pid])) {
                throw new PricingException("Produto {$pid} sem preço na lista selecionada.");
            }
            $line = NegotiationRules::transactionalLine($productsById[$pid], (float) $t['volume'], $matrix, $ctx);
            if (isset($t['negotiatedPrice'])) {
                $line['negotiatedPrice'] = (float) $t['negotiatedPrice'];
            }
            $lines[] = $line;
        }

        if (isset($req['negotiatedTotal']) && $req['negotiatedTotal'] !== null && $lines) {
            $lines = NegotiationRules::redistributeNegotiatedTotal($lines, (float) $req['negotiatedTotal']);
        }

        $interestFactor = $offerResult['interestFactor'] ?? (1 + \App\Pricing\Engine\TimeValue::interestFraction($ctx['financial'], $dueDate, $payment));
        foreach ($lines as &$l) {
            $l['margin'] = NegotiationRules::lineMargin($l, $interestFactor);
            $l['minDeliveryDays'] = NegotiationRules::MIN_DELIVERY_DAYS[$l['portfolioSegment'] ?? ''] ?? 1;
        }
        unset($l);

        return [
            'context' => [
                'client' => ['id' => $client->getId(), 'name' => $client->getName(), 'segment' => $segment, 'segmentSource' => $client->getSegmentSource()],
                'offer' => $offer ? ['id' => $offer->getId(), 'name' => $offer->getName(), 'validTo' => $offer->getValidTo()?->format('Y-m-d')] : null,
                'priceList' => ['id' => $priceList->getId(), 'name' => $priceList->getName(), 'currency' => $priceList->getCurrency()],
                'season' => $season, 'culture' => $culture, 'payment' => $payment, 'dueDate' => $dueDate,
                'mode' => $ctx['mode'], 'areaByCulture' => $areas, 'user' => $userProfile,
            ],
            'interestFactor' => $interestFactor,
            'timeComponent' => \App\Pricing\Engine\TimeValue::label($interestFactor - 1), // juros | antecipação
            'offer' => $offerResult,
            'lines' => $lines,
            'totals' => NegotiationRules::totals($lines, $interestFactor),
            'issues' => NegotiationRules::validate($lines, $dueDate, $today->format('Y-m-d')),
            'calculatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
    }

    /** Recalcula uma negociação salva com as condições vigentes (mantém o total negociado). */
    public function recalculate(Negotiation $n, ?\DateTimeImmutable $today = null): array
    {
        return $this->calculate($n->getCompany(), $n->getCreatedBy(), $this->requestOf($n), $today);
    }

    /** @return array<string, mixed> */
    public function requestOf(Negotiation $n): array
    {
        $items = array_values(array_filter($n->getInputs(), static fn ($i) => ($i['kind'] ?? 'OFERTA') === 'OFERTA'));
        $vt = array_values(array_filter($n->getInputs(), static fn ($i) => ($i['kind'] ?? 'OFERTA') === 'VT'));
        return [
            'clientId' => $n->getClient()->getId(),
            'offerId' => $n->getOffer()?->getId(),
            'priceListId' => $n->getPriceList()->getId(),
            'season' => $n->getSeason(),
            'culture' => $n->getCulture(),
            'dueDate' => $n->getDueDate()->format('Y-m-d'),
            'payment' => $n->getPayment(),
            'mode' => $n->getMode(),
            'items' => $items,
            'transactional' => $vt,
            'negotiatedTotal' => $n->getNegotiatedTotal(),
            'approvedCollectiveAdjustmentPct' => $n->getApprovedCollectiveAdjustmentPct(),
        ];
    }

    /**
     * Esconde preço de lista/cliente, custo e margem de quem não é Pricing/Admin (regra do Odin).
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function redact(array $result): array
    {
        $hidden = ['listPrice', 'clientPrice', 'managementCost', 'margin'];
        // o piso do próprio papel (floorPrice) continua visível: é o limite do consultor.
        foreach ($result['lines'] as &$l) {
            foreach ($hidden as $k) {
                unset($l[$k]);
            }
        }
        unset($l);
        if ($result['offer']) {
            foreach ($result['offer']['items'] as &$i) {
                foreach (['listPriceAtDue', 'minPrice', 'clientPrice', 'initialCollectivePrice', 'calculatedUnitPrice', 'amiPct'] as $k) {
                    unset($i[$k]);
                }
            }
            unset($i);
        }
        foreach (['list', 'client', 'marginValue', 'marginPct'] as $k) {
            unset($result['totals'][$k]);
        }
        return $result;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function own(Company $company, string $class, mixed $id, string $label): object
    {
        $e = $id ? $this->em->find($class, (int) $id) : null;
        if (!$e || $e->getCompany()?->getId() !== $company->getId()) {
            throw new PricingException("{$label} não encontrado(a).");
        }
        return $e;
    }
}
