<?php

namespace App\Pricing\Demo;

use App\Entity\Client;
use App\Entity\ClientCropArea;
use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\FinancialTerm;
use App\Entity\Offer;
use App\Entity\OfferItem;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\Product;
use App\Pricing\Config\CompanySettings;

/**
 * Monta (sem persistir) a empresa de DEMONSTRAÇÃO no modelo v2, com a taxonomia sugerida do Odin
 * e os PREÇOS REAIS da planilha SinAgro Soja 24/25 (data/seed/odin-sinagro-soja-2425.json):
 *  - configuração: padrão sugerido, benefício à vista por célula (3%);
 *  - matriz 6 segmentos × 6 classes (C1, C2 e VIP com os ajustes máximos da planilha; demais
 *    interpolados), ajuste de partida = metade do máximo, autonomia Consultor 1 / Gerente 2 / Diretor 3;
 *  - oferta com um item por produto, grupos por etapa do manejo e combos ILUSTRATIVOS (próprio item,
 *    grupo da etapa e sementes como locomotiva) — a planilha não traz catalisadores e ainda não temos
 *    um exemplo real do Odin;
 *  - clientes C1 (10.000 ha) e VIP (3.500 ha) de soja.
 * Separado do comando para ser testável sem banco (tests/Pricing/DemoV2Test.php).
 */
final class DemoCompanyBuilder
{
    public const SLUG = 'sinova-demo';

    /** Ajuste máximo (%) por segmento × classe. */
    private const MAX_ADJ = [
        'C4' => ['A' => 10, 'B' => 8, 'C' => 7, 'D' => 6, 'S' => 5, 'F' => 3],
        'C3' => ['A' => 15, 'B' => 12, 'C' => 11, 'D' => 9, 'S' => 8, 'F' => 4],
        'C2' => ['A' => 20, 'B' => 18, 'C' => 16, 'D' => 14, 'S' => 12, 'F' => 6],
        'C1' => ['A' => 24, 'B' => 20, 'C' => 18, 'D' => 16, 'S' => 15, 'F' => 8],
        'VIP' => ['A' => 33, 'B' => 28, 'C' => 23, 'D' => 20, 'S' => 15, 'F' => 10],
        'SKAM' => ['A' => 36, 'B' => 30, 'C' => 25, 'D' => 22, 'S' => 18, 'F' => 12],
    ];

    /** Etapa do manejo (fase da planilha) → grupo da oferta. */
    private const GROUP_OF_PHASE = [
        'FERTILIZANTES' => ['FERT', 'Fertilizantes'],
        'SEMENTES' => ['SEM', 'Sementes'],
        'DESSECAÇÃO PRÉ-PLANTIO' => ['DES', 'Dessecação'],
        'TS' => ['TS', 'Tratamento de sementes'],
        'VEGETATIVO' => ['VEG', 'Vegetativo'],
        '1ª REPRODUTIVO' => ['REP', 'Reprodutivo'],
        '2ª REPRODUTIVO' => ['REP', 'Reprodutivo'],
        '3ª REPRODUTIVO' => ['REP', 'Reprodutivo'],
        'DESSECAÇÃO' => ['DES', 'Dessecação'],
    ];

    /**
     * @param array<string, mixed> $seed
     * @return array{company: Company, season: string, priceList: PriceList, products: array<string, Product>,
     *               matrix: list<ClientProductMatrixEntry>, term: FinancialTerm, offer: Offer, clients: list<Client>, persist: list<object>}
     */
    public static function build(array $seed, \DateTimeImmutable $today): array
    {
        $season = $today->format('Y') . '/' . ((int) $today->format('Y') + 1);
        $settings = CompanySettings::defaults()->with(['cashBenefit' => ['mode' => CompanySettings::AVISTA_POR_CELULA, 'pctBySeason' => []]]);
        $company = (new Company())->setName('Sinova (demonstração)')->setSlug(self::SLUG)->setDefaultCurrency('BRL')->setSettings($settings);
        $persist = [$company];

        // Etapa (nome da fase) de cada produto, pela primeira fase em que aparece na planilha.
        $phaseName = [];
        foreach ($seed['offer']['phases'] as $ph) {
            $phaseName[$ph['phase']] = str_replace("\n", ' ', $ph['name']);
        }
        $stageOf = [];
        foreach ($seed['offer']['items'] as $it) {
            if ($it['productId']) {
                $stageOf[$it['productId']] ??= $phaseName[$it['phase']] ?? '';
            }
        }

        $priceList = (new PriceList())->setCompany($company)->setName("Lista Padrão {$season}")->setKind(PriceList::KIND_PADRAO)
            ->setSeason($season)->setCurrency('BRL')->setBaseDate($today->modify('first day of next month'))
            ->setValidFrom($today->modify('-1 month'))->setValidTo($today->modify('+8 months'))
            ->setPaymentModalities(['A_VISTA', 'A_PRAZO']);
        $persist[] = $priceList;

        $products = [];
        foreach ($seed['products'] as $p) {
            $stage = $stageOf[$p['productId']] ?? '';
            $segment = match (true) {
                $stage === 'FERTILIZANTES' => 'FERTILIZANTES',
                $stage === 'SEMENTES' => 'SEMENTES',
                $p['productClass'] === 'A' => 'ESPECIALIDADES',
                default => 'DEFENSIVOS',
            };
            $prod = (new Product())->setCompany($company)->setCode($p['productId'])->setName($p['name'])->setUnit($p['unit'])
                ->setProductClass($p['productClass'])->setPortfolioSegment($segment)->setPackageMultiple((float) $p['packageMultiple']);
            $persist[] = $prod;
            $products[$p['productId']] = $prod;
            $priceList->addItem((new PriceListItem())->setProduct($prod)->setListPrice((float) $p['listPrice'])
                ->setFloorPrice((float) $p['floorPrice'])
                ->setManagementCost(round((float) $p['listPrice'] * 0.70, 6))); // custo ilustrativo (a planilha não traz custo)
        }

        $matrix = [];
        foreach (self::MAX_ADJ as $segment => $byClass) {
            foreach ($byClass as $class => $max) {
                $persist[] = $matrix[] = ((new ClientProductMatrixEntry())->setCompany($company)->setSeason($season)
                    ->setSegment($segment)->setProductClass($class)->setValidFrom($today->modify('-1 month'))
                    ->applyValues([
                        'startAdjustmentPct' => $max / 2,
                        'maxAdjustmentPct' => $max,
                        'roleAutonomyPct' => ['CONSULTOR' => 1, 'GERENTE' => 2, 'DIRETOR' => 3],
                        'cashBenefitPct' => 3,
                    ]));
            }
        }

        $f = $seed['financial'];
        $persist[] = $term = ((new FinancialTerm())->setCompany($company)->setSeason($season)->setCulture('Soja')->setCurrency('BRL')
            ->setMonthlyInterestPct((float) $f['monthlyInterestPct'])
            ->setInterestStartDate($today->modify('first day of next month'))
            ->setMaxDueDate($today->modify('first day of next month')->modify('+9 months'))
            ->setCultureDaysOffset((int) $f['cultureDaysOffset']));

        // ── Oferta v2: um item por produto, grupos por etapa, combos ilustrativos.
        $offer = (new Offer())->setCompany($company)->setName("Oferta Soja {$season}")->setSeason($season)->setCulture('Soja')
            ->setCurrency('BRL')->setValidFrom($today->modify('-1 month'))->setValidTo($today->modify('+6 months'))
            ->setRegionals(['GR - Goiás'])->setPaymentModalities(['A_VISTA', 'A_PRAZO'])->setPriceList($priceList)
            ->setDescription('Produtos, doses e MS% objetivo da planilha "Oferta SinAgro Soja_24_25"; grupos por etapa do manejo; combos ilustrativos.');
        $groups = [];
        $k = 0;
        foreach ($seed['offer']['items'] as $it) {
            $pid = $it['productId'];
            if (!$pid || isset($groups['_seen'][$pid])) {
                continue;
            }
            $groups['_seen'][$pid] = true;
            [$gCode, $gName] = self::GROUP_OF_PHASE[$phaseName[$it['phase']] ?? ''] ?? ['OUT', 'Outros'];
            $code = 'I' . (++$k);
            $groups[$gCode] ??= ['code' => $gCode, 'name' => $gName, 'items' => []];
            $groups[$gCode]['items'][] = $code;
            $isInput = \in_array($gCode, ['FERT', 'SEM'], true);
            $obj = (float) $it['msObjectivePct'];
            $combos = [['type' => 'ITEM', 'ref' => $code, 'discountPct' => $isInput ? 2 : 3], ['type' => 'GRUPO', 'ref' => $gCode, 'discountPct' => 2]];
            if (!$isInput) {
                $combos[] = ['type' => 'GRUPO', 'ref' => 'SEM', 'discountPct' => 2]; // venda casada com a semente (locomotiva)
            }
            $item = (new OfferItem())->applyValues([
                'code' => $code,
                'locomotive' => $gCode === 'SEM',
                'adoptionPct' => $it['adoptionPct'], 'usePct' => $it['usePct'], 'dose' => $it['dose'],
                'msOfferPct' => 0, 'msTriggerPct' => round($obj * 0.4, 1), 'msObjectivePct' => $obj, 'msMaxPct' => $it['msMaxPct'],
                'maxDiscountPct' => $isInput ? 4 : 7,
                'combos' => $combos,
            ])->setSortOrder($k)->setProduct($products[$pid]);
            $offer->addItem($item);
        }
        unset($groups['_seen']);
        $offer->setGroups(array_values($groups));
        $offer->setStatus(Offer::STATUS_ATIVA);
        $persist[] = $offer;

        $clients = [];
        foreach ([['Cliente Demonstração', 'C1', 10000.0], ['Fazenda Boa Vista', 'VIP', 3500.0]] as [$name, $segment, $area]) {
            $client = (new Client())->setCompany($company)->setName($name)->setRegional('GR - Goiás')->setState('GO')->setChannel('DIRETA')
                ->setSegment($segment, Client::SEGMENT_SOURCE_MANUAL);
            $client->addCropArea((new ClientCropArea())->setSeason($season)->setCulture('Soja')->setAreaHa($area));
            $clients[] = $client;
        }

        return [
            'company' => $company, 'season' => $season, 'priceList' => $priceList, 'products' => $products,
            'matrix' => $matrix, 'term' => $term, 'offer' => $offer, 'clients' => $clients, 'persist' => $persist,
        ];
    }
}
