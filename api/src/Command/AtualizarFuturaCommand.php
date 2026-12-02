<?php

namespace App\Command;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\Product;
use App\Entity\User;
use App\Futura\FuturaData;
use App\Pricing\ClientSegmentation;
use App\Pricing\Config\CompanySettings;
use App\Pricing\Demo\FuturaCompanyBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Atualiza a Futura Tintas JÁ EXISTENTE com dados novos em data/futura/ (base de vendas e artifact),
 * sem apagar negociações, usuários nem a configuração feita na tela:
 *  - política do artifact (PIS/COFINS, ICMS por UF, margem do pedido, índice de preço, desconto livre);
 *  - lista de referência do período: preço e custo dos produtos (cria os que faltarem);
 *  - clientes por código ERP: volume, situação de recompra, município, tipo de loja, porte,
 *    negociador; re-segmenta quem não tem segmento manual; cria os novos (dono = 1º negociador).
 * Classe e segmento de portfólio dos produtos já cadastrados NÃO mudam (podem ter sido acertados).
 *
 *   bin/console app:futura:atualizar            # aplica
 *   bin/console app:futura:atualizar --simular  # só mostra o que mudaria
 */
#[AsCommand(name: 'app:futura:atualizar', description: 'Atualiza preços, política e carteira da Futura com os dados de data/futura/.')]
final class AtualizarFuturaCommand extends Command
{
    private const CHAVES_POLITICA = ['netRevenueTaxPct', 'icmsFactorByUf', 'icmsFactorDefault', 'orderMargin', 'priceIndex', 'regionByUf', 'freeDiscountProducts'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FuturaData $data,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('simular', null, InputOption::VALUE_NONE, 'Não grava; só mostra o resumo.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var Company|null $company */
        $company = $this->em->getRepository(Company::class)->findOneBy(['slug' => FuturaCompanyBuilder::SLUG]);
        if (!$company) {
            $io->error('A Futura Tintas ainda não existe: rode app:futura:seed.');
            return Command::FAILURE;
        }
        $novo = FuturaCompanyBuilder::build($this->data->json('seed.json'), new \DateTimeImmutable('today'), $this->data->artifact());
        $r = ['politica' => 0, 'precos' => 0, 'produtosNovos' => 0, 'clientes' => 0, 'clientesNovos' => 0, 'segmentos' => 0];

        // ── política: só as chaves que vêm do artifact
        if ($novo['realPrices']) {
            $patch = array_intersect_key($novo['company']->settings()->toArray(), array_flip(self::CHAVES_POLITICA));
            $atual = $company->settings();
            if (array_intersect_key($atual->toArray(), $patch) != $patch) {
                $company->setSettings($atual->with($patch));
                $r['politica'] = 1;
            }
        }
        $cfg = $company->settings();

        // ── produtos e lista de referência do período
        $produtos = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company]) as $p) {
            $produtos[$p->getCode()] = $p;
        }
        $lista = $this->em->getRepository(PriceList::class)->findOneBy(['company' => $company, 'season' => $novo['period'], 'kind' => PriceList::KIND_PADRAO, 'valid' => true], ['id' => 'DESC']);
        if (!$lista) {
            $lista = $novo['priceList']->setCompany($company);
            foreach ($lista->getItems() as $i) {
                $i->setProduct($produtos[$i->getProduct()->getCode()] ?? $this->novoProduto($i->getProduct(), $company, $produtos, $r));
            }
            $this->em->persist($lista);
            $r['precos'] = $lista->getItems()->count();
        } else {
            $itens = [];
            foreach ($lista->getItems() as $i) {
                $itens[$i->getProduct()->getCode()] = $i;
            }
            foreach ($novo['priceList']->getItems() as $n) {
                /** @var PriceListItem $n */
                $code = $n->getProduct()->getCode();
                $item = $itens[$code] ?? null;
                if (!$item) {
                    $prod = $produtos[$code] ?? $this->novoProduto($n->getProduct(), $company, $produtos, $r);
                    $lista->addItem((new PriceListItem())->setProduct($prod)->setListPrice($n->getListPrice())->setFloorPrice(0)->setManagementCost($n->getManagementCost()));
                    $r['precos']++;
                } elseif (abs($item->getListPrice() - $n->getListPrice()) > 1e-6 || abs((float) $item->getManagementCost() - (float) $n->getManagementCost()) > 1e-6) {
                    $item->setListPrice($n->getListPrice())->setManagementCost($n->getManagementCost());
                    $r['precos']++;
                }
            }
            if ($novo['realPrices'] && str_starts_with($lista->getName(), 'Lista DEMO')) {
                $lista->setName("Referência {$novo['period']} (sem ICMS)");
            }
        }

        // ── clientes
        $clientes = [];
        foreach ($this->em->getRepository(Client::class)->findBy(['company' => $company]) as $c) {
            if ($c->getErpCode()) {
                $clientes[$c->getErpCode()] = $c;
            }
        }
        $dono = $this->em->getRepository(User::class)->findOneBy(['company' => $company, 'commercialRole' => 'NEGOCIADOR']);
        foreach ($novo['clients'] as $n) {
            /** @var Client $n */
            $c = $clientes[$n->getErpCode()] ?? null;
            if (!$c) {
                $this->em->persist($n->setCompany($company)->setOwner($dono));
                $r['clientesNovos']++;
                continue;
            }
            $antes = [$c->getVolume12m(), $c->getPurchaseStatus(), $c->getCityCode(), $c->getStoreType(), $c->getPorte(), $c->getNegotiatorCode(), $c->getSegment()];
            $c->setVolume12m($n->getVolume12m())->setPurchaseStatus($n->getPurchaseStatus() ?? $c->getPurchaseStatus())
                ->setCityCode($n->getCityCode() ?? $c->getCityCode())->setStoreType($n->getStoreType() ?? $c->getStoreType())
                ->setPorte($n->getPorte() ?? $c->getPorte())->setNegotiatorCode($n->getNegotiatorCode() ?? $c->getNegotiatorCode());
            if (!$c->getState() && $n->getState()) {
                $c->setState($n->getState());
            }
            $seg = $c->getSegment();
            ClientSegmentation::apply($c, $cfg);
            $r['segmentos'] += (int) ($seg !== $c->getSegment());
            $depois = [$c->getVolume12m(), $c->getPurchaseStatus(), $c->getCityCode(), $c->getStoreType(), $c->getPorte(), $c->getNegotiatorCode(), $c->getSegment()];
            $r['clientes'] += (int) ($antes != $depois);
        }

        $resumo = sprintf('Política %s · %d preços novos ou alterados · %d produtos novos · %d clientes atualizados (%d mudaram de segmento) · %d clientes novos.',
            $r['politica'] ? 'atualizada' : 'sem mudança', $r['precos'], $r['produtosNovos'], $r['clientes'], $r['segmentos'], $r['clientesNovos']);
        if ($input->getOption('simular')) {
            $io->note('SIMULAÇÃO — nada gravado. ' . $resumo);
            return Command::SUCCESS;
        }
        $this->em->flush();
        $io->success($resumo);
        return Command::SUCCESS;
    }

    /** @param array<string, Product> $produtos */
    private function novoProduto(Product $modelo, Company $company, array &$produtos, array &$r): Product
    {
        $modelo->setCompany($company);
        $this->em->persist($modelo);
        $produtos[$modelo->getCode()] = $modelo;
        $r['produtosNovos']++;
        return $modelo;
    }
}
