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
use App\Pricing\Config\CompanySettings;
use App\Pricing\Engine\Negotiation as NegotiationRules;
use App\Pricing\Engine\OfferPricing;
use App\Pricing\Engine\OrderMargin;
use App\Pricing\Engine\PriceMatrix;
use App\Pricing\Engine\TimeValue;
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
 *   clientId, offerId|null, priceListId?, season, culture, channel?, dueDate (Y-m-d; à vista = data
 *   do pagamento), payment, area? (ha da cultura — sobrepõe a área do CRM, propriedades selecionadas),
 *   items?: [{code, volume?, negotiatedPrice?}]                      ← linhas da oferta
 *   transactional?: [{productId, volume, negotiatedPrice? | discountPct?}] ← linhas VT
 *   negotiatedTotal?
 * A exceção aprovada (%) não vem da tela: é da negociação salva (`$exceptionPct`).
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
    public function calculate(Company $company, User $user, array $req, ?\DateTimeImmutable $today = null, float $exceptionPct = 0.0): array
    {
        $today ??= new \DateTimeImmutable('today');
        $cfg = $company->settings();
        $client = $this->own($company, Client::class, $req['clientId'] ?? null, 'Cliente');
        $offer = !empty($req['offerId']) ? $this->own($company, Offer::class, $req['offerId'], 'Oferta') : null;
        $season = (string) ($req['season'] ?? $offer?->getSeason() ?? '');
        $culture = (string) ($req['culture'] ?? $offer?->getCulture() ?? '');
        $payment = (string) ($req['payment'] ?? TimeValue::A_PRAZO);
        $dueDate = (string) ($req['dueDate'] ?? '');
        if (!$season || !$dueDate || ($cfg->requiresCulture() && !$culture)) {
            throw new PricingException($cfg->requiresCulture()
                ? 'Informe safra, cultura e data de vencimento.'
                : sprintf('Informe %s e data de vencimento.', mb_strtolower($cfg->periodLabel())));
        }
        $channel = ($req['channel'] ?? null) ?: ($client->getChannel() ?? ($cfg->channelCodes()[0] ?? null));
        if ($channel !== null && !\in_array($channel, $cfg->channelCodes(), true)) {
            throw new PricingException("Canal de venda {$channel} não existe na configuração da empresa.");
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
        if (!$priceList->allowsChannel($channel)) {
            throw new PricingException('Lista de preços não vale para o canal de venda escolhido.');
        }

        $segment = $client->getSegment();
        if (!$segment) {
            throw new PricingException($cfg->segmentationBasis() === CompanySettings::SEGMENTACAO_VOLUME
                ? 'Cliente sem segmento: importe o volume dos últimos 12 meses (ou informe o segmento).'
                : 'Cliente sem segmento: cadastre a área plantada por cultura da safra (ou informe o segmento).');
        }

        // Sem cultura (tintas), a condição financeira é a "geral" do período: culture = ''.
        $term = $this->em->getRepository(FinancialTerm::class)->findOneBy(
            ['company' => $company, 'season' => $season, 'culture' => $culture, 'currency' => $priceList->getCurrency(), 'valid' => true]);
        if (!$term) {
            throw new PricingException(trim("Sem condição financeira para {$culture} {$season} em {$priceList->getCurrency()}."));
        }
        if ($term->getMaxDueDate() && $dueDate > $term->getMaxDueDate()->format('Y-m-d') && $payment !== TimeValue::A_VISTA) {
            throw new PricingException('Prazo superior ao permitido — ajuste o vencimento.');
        }

        $matrix = new PriceMatrix(array_map(
            static fn (ClientProductMatrixEntry $e) => $e->toEngine(),
            $this->matrixRepo->vigentes($company, $season, $today),
        ));
        $products = array_map(static function (PriceListItem $i) use ($cfg) {
            $p = $i->toEngine();
            $free = $cfg->freeDiscountPct($i->getProduct()->getCode());
            if ($free !== null) {
                $p['freeDiscountMaxPct'] = $free;
            }
            return $p;
        }, $priceList->getItems()->toArray());
        $productsById = array_column($products, null, 'productId');

        // Sem cultura (tintas), a oferta é por META DE VOLUME: cada item traz a meta em embalagens no
        // campo "dose" e a "área" vale 1 — o share vira "% da meta atingida".
        $area = !$cfg->requiresCulture() ? 1.0 : (isset($req['area']) && $req['area'] !== '' && $req['area'] !== null
            ? (float) $req['area']
            : (float) ($req['areaByCulture'][$culture] ?? $client->areaByCulture($season)[$culture] ?? 0));
        $role = $user->getCommercialRole();
        $index = $cfg->priceIndexFor($client->getStoreType(), $client->getPorte(), $client->getState());
        $ctx = [
            'listPriceFactor' => $index['factor'],
            'segment' => $segment,
            'channel' => $channel,
            'role' => $role,
            'roleChain' => $cfg->roleChain(),
            'autonomyMode' => $cfg->autonomyMode(),
            'payment' => $payment,
            'dueDate' => $dueDate,
            'financial' => $term->toEngine(),
            'area' => $area,
            'cashBenefitMode' => $cfg->cashBenefitMode(),
            'cashBenefitSeasonPct' => $cfg->cashBenefitPctForSeason($season),
            'capTotalDiscountAtMatrixMax' => $cfg->capTotalDiscountAtMatrixMax(),
            'exceptionPct' => $exceptionPct,
        ];

        // ── Linhas da oferta
        $offerResult = null;
        $lines = [];
        $restrictions = null;
        if ($offer) {
            if (!$offer->isAvailableOn($today)) {
                throw new PricingException('Oferta fora do período de validade (oferta inválida).');
            }
            if ($offer->getPaymentModalities() && !\in_array($payment, $offer->getPaymentModalities(), true)) {
                throw new PricingException('Modalidade de pagamento não configurada nesta oferta.');
            }
            if ($offer->getChannels() && $channel !== null && !\in_array($channel, $offer->getChannels(), true)) {
                throw new PricingException('Oferta não configurada para o canal de venda escolhido.');
            }
            $restrictions = $offer->restrictions();
            $offerResult = OfferPricing::price([
                'offer' => $offer->toEngine(),
                'products' => $products,
                'matrix' => $matrix,
                'context' => $ctx,
                'items' => $req['items'] ?? [],
            ]);
            $negotiatedByCode = [];
            foreach ($req['items'] ?? [] as $i) {
                if (isset($i['negotiatedPrice']) && $i['negotiatedPrice'] !== '' && $i['negotiatedPrice'] !== null) {
                    $negotiatedByCode[(string) $i['code']] = (float) $i['negotiatedPrice'];
                }
            }
            $lines = NegotiationRules::linesFromOffer($offerResult, $products, $negotiatedByCode);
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
            if (isset($t['negotiatedPrice']) && $t['negotiatedPrice'] !== '' && $t['negotiatedPrice'] !== null) {
                $line['negotiatedPrice'] = (float) $t['negotiatedPrice'];
            } elseif (isset($t['discountPct']) && $t['discountPct'] !== '' && $t['discountPct'] !== null) {
                // Desconto em % sobre a lista (simulador do artifact e kits de entrada).
                $line['negotiatedPrice'] = $line['listPrice'] * (1 - (float) $t['discountPct'] / 100);
            }
            $line['discountPct'] = $line['listPrice'] > 0 ? 100 * (1 - $line['negotiatedPrice'] / $line['listPrice']) : 0.0;
            $line['code'] = $productsById[$pid]['code'] ?? null;
            $lines[] = $line;
        }

        if (isset($req['negotiatedTotal']) && $req['negotiatedTotal'] !== null && $req['negotiatedTotal'] !== '' && $lines) {
            $lines = NegotiationRules::redistributeNegotiatedTotal($lines, (float) $req['negotiatedTotal']);
        }

        $interestFactor = 1 + TimeValue::fractionUntil($ctx['financial'], $dueDate);
        foreach ($lines as &$l) {
            $l['margin'] = NegotiationRules::lineMargin($l, $interestFactor, $cfg->netRevenueTaxPct());
            $l['minDeliveryDays'] = $cfg->minDeliveryDays($l['portfolioSegment'] ?? null);
        }
        unset($l);

        $issues = NegotiationRules::validate($lines, $dueDate, $today->format('Y-m-d'));
        $orderMargin = null;
        if (($om = $cfg->orderMargin()) && $lines) {
            $orderMargin = OrderMargin::evaluate($lines, $interestFactor, $cfg->netRevenueTaxPct(), $om['minPct'], $om['idealPct']);
            if ($orderMargin['status'] === OrderMargin::ABAIXO && $exceptionPct <= 0) {
                $issues[] = ['code' => 'MARGEM_PEDIDO_ABAIXO', 'message' => 'Pedido abaixo da margem mínima: some produtos, reduza descontos ou peça exceção'];
            }
        }

        return [
            'context' => [
                'client' => ['id' => $client->getId(), 'name' => $client->getName(), 'segment' => $segment, 'segmentSource' => $client->getSegmentSource(),
                    'state' => $client->getState(), 'storeType' => $client->getStoreType(), 'porte' => $client->getPorte()],
                'priceIndex' => $index,
                'icmsFactor' => $cfg->icmsFactor($client->getState()),
                'offer' => $offer ? ['id' => $offer->getId(), 'name' => $offer->getName(), 'validTo' => $offer->getValidTo()?->format('Y-m-d'), 'restrictions' => $restrictions] : null,
                'priceList' => ['id' => $priceList->getId(), 'name' => $priceList->getName(), 'currency' => $priceList->getCurrency()],
                'season' => $season, 'culture' => $culture, 'channel' => $channel, 'payment' => $payment, 'dueDate' => $dueDate,
                'area' => $area,
                'role' => ['code' => $role, 'name' => $cfg->roleName($role)],
                'autonomyMode' => $cfg->autonomyMode(),
                'exceptionPct' => $exceptionPct,
                'capTotalDiscountAtMatrixMax' => $cfg->capTotalDiscountAtMatrixMax(),
            ],
            'interestFactor' => $interestFactor,
            'timeComponent' => TimeValue::label($interestFactor - 1), // juros | antecipação
            'offer' => $offerResult,
            'lines' => $lines,
            'totals' => NegotiationRules::totals($lines, $interestFactor, $cfg->netRevenueTaxPct()),
            'orderMargin' => $orderMargin,
            'issues' => $issues,
            'calculatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
    }

    /** Recalcula uma negociação salva com as condições vigentes (mantém o total negociado). */
    public function recalculate(Negotiation $n, ?\DateTimeImmutable $today = null): array
    {
        return $this->calculate($n->getCompany(), $n->getCreatedBy(), $this->requestOf($n), $today, $n->getApprovedExceptionPct());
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
            'channel' => $n->getChannel(),
            'area' => $n->getArea(),
            'dueDate' => $n->getDueDate()->format('Y-m-d'),
            'payment' => $n->getPayment(),
            'items' => array_map(static fn ($i) => array_diff_key($i, ['kind' => 1]), $items),
            'transactional' => array_map(static fn ($i) => array_diff_key($i, ['kind' => 1]), $vt),
            'negotiatedTotal' => $n->getNegotiatedTotal(),
        ];
    }

    /**
     * Esconde do comercial o que não é dele (regra do Odin): preço cliente, custo e margem. A lista
 * fica visível — é de onde o preço negociado parte (spec v2 §6).
     * Se a oferta tem a restrição "sem preços visíveis", esconde também os preços unitários — o
     * consultor vê só os totais.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function redact(array $result): array
    {
        $hidePrices = !empty($result['context']['offer']['restrictions']['hidePrices']);
        $hidden = ['clientPrice', 'managementCost', 'margin'];
        if ($hidePrices) {
            $hidden = array_merge($hidden, ['listPrice', 'offerPrice', 'floorPrice', 'negotiatedPrice']);
        }
        foreach ($result['lines'] as &$l) {
            foreach ($hidden as $k) {
                unset($l[$k]);
            }
        }
        unset($l);
        if ($result['offer']) {
            $itemHidden = ['clientPrice', 'capPrice'];
            if ($hidePrices) {
                $itemHidden = array_merge($itemHidden, ['listPriceAtDue', 'offerPrice', 'floorPrice']);
            }
            foreach ($result['offer']['items'] as &$i) {
                foreach ($itemHidden as $k) {
                    unset($i[$k]);
                }
            }
            unset($i);
            unset($result['offer']['totals']['client'], $result['offer']['totals']['savingsVsClient']);
        }
        foreach (['client', 'marginValue', 'marginPct'] as $k) {
            unset($result['totals'][$k]);
        }
        // Margem do pedido: o comercial vê o SINAL (status), a folga e o desconto possível da massa,
        // nunca a margem em % nem o custo (regra do artifact: "margem só como sinal").
        if (!empty($result['orderMargin'])) {
            foreach (['marginPct', 'netRevenue', 'cost', 'shortfall', 'minPct', 'idealPct'] as $k) {
                unset($result['orderMargin'][$k]);
            }
        }
        $result['pricesHidden'] = $hidePrices;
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
