<?php

namespace App\Pricing\Demo;

use App\Entity\Client;
use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\FinancialTerm;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\Product;
use App\Pricing\ClientSegmentation;
use App\Pricing\Config\CompanySettings;

/**
 * Monta (sem persistir) a FUTURA TINTAS a partir do seed da base de vendas
 * (tools/futura/build_seed.py → data/futura/seed.json, ou a amostra anonimizada dos testes).
 *
 * O que é REAL (vem da base de vendas): clientes, UF/município, volume anualizado → segmento,
 * produtos (linha + embalagem), galões por embalagem, classe/portfólio por palavra-chave.
 *
 * Com os dados do ARTIFACT "Novos clientes" (tools/futura/extract_artifact.py → $artifact):
 *  - catálogo: preço de referência SEM ICMS e custo por produto (lista e custo gerencial REAIS);
 *  - política: PIS/COFINS, ICMS por UF, margem do pedido 25%/30%, índice de preço por tipo de loja ×
 *    porte × região ("desconto por tamanho que já damos hoje"), massa com desconto livre até 50%;
 *  - carteira: situação de recompra, município, tipo de loja e porte (base do CNPJ), negociador.
 *  Com o índice de preço fazendo o papel do "preço normal do cliente", a matriz por volume parte de 0%.
 *
 * Sem o artifact (ou para o que ele não cobre), fica FICTÍCIO e marcado "DEMO":
 *  - preço de lista por galão por classe (PRECO_GALAO_DEMO), custo gerencial = 65% da lista;
 *  - em qualquer caso: tetos da matriz (AJUSTE_MAX_DEMO), autonomia por papel, juros de 1,5% a.m.
 *    após 28 dias, benefício à vista de 2% — até a Futura confirmar a política.
 *
 * Unidade de venda = a EMBALAGEM (LT, BD, GL, QT…): volume em embalagens, preço por embalagem.
 * Período comercial = o ano (campo `season` do motor). Sem cultura: condição financeira geral (culture '').
 */
final class FuturaCompanyBuilder
{
    public const SLUG = 'futura-tintas';

    /** R$ por galão, por classe — FICTÍCIO. */
    public const PRECO_GALAO_DEMO = ['PREMIUM' => 120.0, 'STANDARD' => 75.0, 'ECONOMICA' => 45.0, 'COMPLEMENTO' => 40.0, 'ESPECIAL' => 95.0];

    /** Ajuste máximo (%) sobre a lista por segmento × classe — FICTÍCIO. Partida = metade do máximo. */
    public const AJUSTE_MAX_DEMO = [
        'BRONZE' => ['PREMIUM' => 4, 'STANDARD' => 4, 'ECONOMICA' => 3, 'COMPLEMENTO' => 3, 'ESPECIAL' => 3],
        'PRATA' => ['PREMIUM' => 8, 'STANDARD' => 7, 'ECONOMICA' => 5, 'COMPLEMENTO' => 5, 'ESPECIAL' => 6],
        'OURO' => ['PREMIUM' => 12, 'STANDARD' => 10, 'ECONOMICA' => 8, 'COMPLEMENTO' => 8, 'ESPECIAL' => 9],
        'DIAMANTE' => ['PREMIUM' => 16, 'STANDARD' => 14, 'ECONOMICA' => 11, 'COMPLEMENTO' => 10, 'ESPECIAL' => 12],
        'PLATINA' => ['PREMIUM' => 20, 'STANDARD' => 18, 'ECONOMICA' => 14, 'COMPLEMENTO' => 13, 'ESPECIAL' => 15],
        'KEY' => ['PREMIUM' => 24, 'STANDARD' => 22, 'ECONOMICA' => 17, 'COMPLEMENTO' => 15, 'ESPECIAL' => 18],
    ];

    /** Autonomia por papel (%), em cascata — FICTÍCIO. */
    public const AUTONOMIA_DEMO = ['NEGOCIADOR' => 2, 'SUPERVISOR' => 2, 'GERENTE' => 3, 'DIRETOR' => 5];

    /** Letra da unidade no catálogo do artifact → embalagem da base de vendas. */
    private const PACOTE = ['L' => 'LT', 'B' => 'BD', 'G' => 'GL', 'Q' => 'QT'];

    /** Dias da lista sem juros (prazo padrão do preço de lista) — FICTÍCIO. */
    public const PRAZO_LISTA_DIAS = 28;

    /**
     * @param array<string, mixed> $seed
     * @param array<string, mixed>|null $artifact {catalogo, politica, carteira, ufByCity} do extract_artifact.py
     * @return array{company: Company, period: string, priceList: PriceList, products: array<string, Product>,
     *               matrix: list<ClientProductMatrixEntry>, term: FinancialTerm, clients: list<Client>,
     *               negotiatorOf: array<string, string>, persist: list<object>, withoutPrice: list<string>, realPrices: bool}
     */
    public static function build(array $seed, \DateTimeImmutable $today, ?array $artifact = null): array
    {
        $period = $today->format('Y');
        $catalog = array_column($artifact['catalogo'] ?? [], null, 'code');
        $real = (bool) $catalog;
        $patch = ['cashBenefit' => ['mode' => CompanySettings::AVISTA_FIXO_SAFRA, 'pctBySeason' => [$period => 2]]];
        if ($pol = $artifact['politica'] ?? null) {
            $patch += [
                'netRevenueTaxPct' => $pol['pisCofinsPct'],
                'icmsFactorByUf' => $pol['icmsFactorByUf'],
                'icmsFactorDefault' => $pol['icmsFactorDefault'],
                'orderMargin' => ['minPct' => $pol['minOrderMarginPct'], 'idealPct' => $pol['idealOrderMarginPct']],
                'priceIndex' => $pol['priceIndex'],
                'regionByUf' => $pol['regionByUf'],
                'freeDiscountProducts' => $pol['freeDiscountProducts'],
            ];
        }
        $settings = CompanySettings::futura()->with($patch);
        $company = (new Company())->setName('Futura Tintas')->setSlug(self::SLUG)->setDefaultCurrency('BRL')->setSettings($settings);
        $persist = [$company];

        $priceList = (new PriceList())->setCompany($company)
            ->setName($real ? "Referência {$period} (sem ICMS)" : "Lista DEMO {$period} (preços fictícios)")
            ->setKind(PriceList::KIND_PADRAO)->setSeason($period)->setCurrency('BRL')->setBaseDate($today)
            ->setValidFrom($today->modify('-1 month'))->setValidTo($today->modify('+12 months'))
            ->setPaymentModalities(['A_VISTA', 'A_PRAZO']);
        $persist[] = $priceList;

        $classes = $settings->classCodes();
        $portfolio = $settings->portfolioSegments();
        $products = [];
        $withoutPrice = [];
        $seedProducts = $seed['products'];
        $inSeed = array_flip(array_column($seedProducts, 'code'));
        foreach ($catalog as $code => $c) {
            if (!isset($inSeed[$code])) { // produto do catálogo sem venda na base: entra como Standard a confirmar
                $seedProducts[] = ['code' => $code, 'name' => mb_strtoupper($c['name']), 'package' => self::PACOTE[$c['unitLetter']] ?? $c['unitLetter'],
                    'gallonsPerUnit' => round($c['liters'] / 3.6, 4), 'productClass' => 'STANDARD', 'portfolioSegment' => 'TINTAS', 'classConfirmed' => false];
            }
        }
        foreach ($seedProducts as $p) {
            if (!\in_array($p['productClass'], $classes, true) || !\in_array($p['portfolioSegment'], $portfolio, true)) {
                throw new \InvalidArgumentException("Produto {$p['code']} com classe/portfólio fora da configuração.");
            }
            $prod = (new Product())->setCompany($company)->setCode($p['code'])->setName(trim("{$p['name']} {$p['package']}"))
                ->setUnit($p['package'])->setProductClass($p['productClass'])->setPortfolioSegment($p['portfolioSegment'])
                ->setSubsegment($p['classConfirmed'] ? null : 'CLASSE A CONFIRMAR')->setPackageMultiple(1.0);
            $persist[] = $prod;
            $products[$p['code']] = $prod;
            if ($real) {
                $c = $catalog[$p['code']] ?? null;
                if (!$c || $c['priceRef'] <= 0) {
                    $withoutPrice[] = $p['code']; // fica cadastrado, mas fora da lista: não dá para vender sem preço
                    continue;
                }
                $prod->setName(trim("{$c['name']} {$c['package']}"));
                $priceList->addItem((new PriceListItem())->setProduct($prod)->setListPrice((float) $c['priceRef'])->setFloorPrice(0)
                    ->setManagementCost((float) $c['cost']));
                continue;
            }
            $list = round(self::PRECO_GALAO_DEMO[$p['productClass']] * (float) $p['gallonsPerUnit'], 2);
            $priceList->addItem((new PriceListItem())->setProduct($prod)->setListPrice($list)->setFloorPrice(0)
                ->setManagementCost(round($list * 0.65, 4)));
        }

        $matrix = [];
        foreach (self::AJUSTE_MAX_DEMO as $segment => $byClass) {
            foreach ($byClass as $class => $max) {
                $persist[] = $matrix[] = (new ClientProductMatrixEntry())->setCompany($company)->setSeason($period)
                    ->setSegment($segment)->setProductClass($class)->setValidFrom($today->modify('-1 month'))
                    ->applyValues([
                        // Com o índice de preço do artifact, o "preço normal" já é o do porte: a matriz parte de 0.
                        'startAdjustmentPct' => $real ? 0 : $max / 2,
                        'maxAdjustmentPct' => $max,
                        'roleAutonomyPct' => self::AUTONOMIA_DEMO,
                        'cashBenefitPct' => 0,
                    ]);
            }
        }

        $persist[] = $term = (new FinancialTerm())->setCompany($company)->setSeason($period)->setCulture('')->setCurrency('BRL')
            ->setMonthlyInterestPct(1.5)
            ->setInterestStartDate($today->modify('+' . self::PRAZO_LISTA_DIAS . ' days'))
            ->setMaxDueDate($today->modify('+120 days'))
            ->setApplyAnticipation(false);

        $carteira = array_column($artifact['carteira'] ?? [], null, 'erpCode');
        $seedClients = $seed['clients'];
        $inSeedCli = array_flip(array_column($seedClients, 'erpCode'));
        $fator = (float) ($artifact['politica']['source']['annualFactor'] ?? 1.2);
        foreach ($carteira as $code => $k) {
            if (!isset($inSeedCli[$code])) { // cliente da carteira (jan–out) que não estava na base de vendas (jan–ago)
                $seedClients[] = ['erpCode' => $code, 'name' => $k['name'], 'state' => null, 'city' => null, 'negotiator' => $k['negotiator'],
                    'volumeGal12m' => round($k['volumeMilL8m'] * 1000 / 3.6 * $fator, 2)];
            }
        }
        $clients = [];
        $negotiatorOf = [];
        foreach ($seedClients as $c) {
            $client = (new Client())->setCompany($company)->setName($c['name'])->setErpCode($c['erpCode'])
                ->setState($c['state'] ?: null)->setCity($c['city'] ?? null)->setChannel('REVENDA')
                ->setVolume12m((float) $c['volumeGal12m'])->setNegotiatorCode((string) $c['negotiator']);
            if ($k = $carteira[$c['erpCode']] ?? null) {
                $client->setPurchaseStatus($k['purchaseStatus'])->setCityCode($k['cityCode'])
                    ->setStoreType($k['storeType'])->setPorte($k['porte'])->setDocument($k['cnpjRoot'] ?: null);
                if (!$client->getState() && isset($artifact['ufByCity'][$k['cityCode']])) {
                    $client->setState($artifact['ufByCity'][$k['cityCode']]);
                }
            }
            ClientSegmentation::apply($client, $settings);
            $clients[] = $client;
            $negotiatorOf[$c['erpCode']] = (string) $c['negotiator'];
        }

        return [
            'company' => $company, 'period' => $period, 'priceList' => $priceList, 'products' => $products,
            'matrix' => $matrix, 'term' => $term, 'clients' => $clients, 'negotiatorOf' => $negotiatorOf, 'persist' => $persist,
            'withoutPrice' => $withoutPrice, 'realPrices' => $real,
        ];
    }
}
