<?php

namespace App\Command;

use App\Entity\Client;
use App\Entity\ClientCropArea;
use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\FinancialTerm;
use App\Entity\Offer;
use App\Entity\OfferItem;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\PricingProfile;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Carrega a empresa de DEMONSTRAÇÃO com a configuração REAL da planilha Odin/SinAgro
 * (Soja 24/25): 25 produtos com preço, matriz cliente × produto (32 linhas: 8 segmentos × 4 classes), a oferta estruturada
 * de 20 fases e 3 usuários (pricing, comercial RTV, aprovador GRV), senha "zeus".
 *
 * As DATAS são deslocadas para hoje (vigência e início dos juros), senão a oferta de 2024 nasceria
 * vencida; preços e regras ficam idênticos aos da planilha.
 */
#[AsCommand(name: 'app:zeus:seed-demo', description: 'Cria a empresa de demonstração a partir da planilha Odin (Soja 24/25).')]
final class SeedDemoCommand extends Command
{
    private const SLUG = 'sinova-demo';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Apaga a empresa demo antes de recriar (só a demo).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $seed = json_decode((string) file_get_contents($this->projectDir . '/data/seed/odin-sinagro-soja-2425.json'), true);

        if ($this->em->getRepository(Company::class)->findOneBy(['slug' => self::SLUG])) {
            if (!$input->getOption('reset')) {
                $io->warning('Empresa demo já existe. Use --reset para recriar.');
                return Command::SUCCESS;
            }
            $io->error('Para recriar, apague o banco de dev (docker compose down -v) — reset seletivo ainda não implementado.');
            return Command::FAILURE;
        }

        $today = new \DateTimeImmutable('today');
        $season = $today->format('Y') . '/' . ((int) $today->format('Y') + 1);
        $company = (new Company())->setName('Sinova (demonstração)')->setSlug(self::SLUG)->setDefaultCurrency('BRL');
        $this->em->persist($company);

        $profiles = [];
        foreach ($seed['profiles'] as $p) {
            $profiles[$p['name']] = (new PricingProfile())->setCompany($company)->setName($p['name'])
                ->setAmiGroup($p['amiGroup'])->setMaxIndividualAdjustmentSharePct((float) $p['maxIndividualAdjustmentSharePct']);
            $this->em->persist($profiles[$p['name']]);
        }

        $segmentByPhase = [];
        foreach ($seed['offer']['phases'] as $ph) {
            $segmentByPhase[$ph['phase']] = match ($ph['name']) {
                'FERTILIZANTES' => 'FERTILIZANTES',
                'SEMENTES' => 'SEMENTES',
                default => 'DEFENSIVOS',
            };
        }
        $phaseOfProduct = [];
        foreach ($seed['offer']['items'] as $it) {
            if ($it['productId']) {
                $phaseOfProduct[$it['productId']] ??= $it['phase'];
            }
        }

        $priceList = (new PriceList())->setCompany($company)->setName("Lista Padrão {$season}")->setKind(PriceList::KIND_PADRAO)
            ->setSeason($season)->setCurrency('BRL')->setBaseDate($today->modify('first day of next month'))
            ->setValidFrom($today->modify('-1 month'))->setValidTo($today->modify('+8 months'))
            ->setPaymentModalities(['A_VISTA', 'A_PRAZO']);
        $this->em->persist($priceList);

        $products = [];
        foreach ($seed['products'] as $p) {
            $segment = $p['productClass'] === 'A' ? 'ESPECIALIDADES' : ($segmentByPhase[$phaseOfProduct[$p['productId']] ?? 0] ?? 'DEFENSIVOS');
            $prod = (new Product())->setCompany($company)->setCode($p['productId'])->setName($p['name'])->setUnit($p['unit'])
                ->setProductClass($p['productClass'])->setPortfolioSegment($segment)->setPackageMultiple((float) $p['packageMultiple']);
            $this->em->persist($prod);
            $products[$p['productId']] = $prod;
            $priceList->addItem((new PriceListItem())->setProduct($prod)->setListPrice((float) $p['listPrice'])
                ->setFloorPrice((float) $p['floorPrice'])
                ->setManagementCost(round((float) $p['listPrice'] * 0.70, 6)) // custo ilustrativo (a planilha não traz custo)
                ->setOfferBaseDiscountPct((float) $p['offerBaseDiscountPct'])
                ->setOfferMinDiscountPct((float) $p['offerMinDiscountPct'])
                ->setOfferMaxDiscountPct((float) $p['offerMaxDiscountPct']));
        }

        foreach ($seed['matrix'] as $m) {
            if (trim($m['segment']) === '' || trim($m['productClass']) === '') {
                continue; // linhas em branco da planilha
            }
            $this->em->persist((new ClientProductMatrixEntry())->setCompany($company)->setSeason($season)
                ->setSegment($m['segment'])->setProductClass($m['productClass'])
                ->setValidFrom($today->modify('-1 month'))->applyValues($m));
        }

        $f = $seed['financial'];
        $this->em->persist((new FinancialTerm())->setCompany($company)->setSeason($season)->setCulture('Soja')->setCurrency('BRL')
            ->setMonthlyInterestPct((float) $f['monthlyInterestPct'])
            ->setInterestStartDate($today->modify('first day of next month'))
            ->setMaxDueDate($today->modify('first day of next month')->modify('+9 months'))
            ->setCultureDaysOffset((int) $f['cultureDaysOffset']));

        $offer = (new Offer())->setCompany($company)->setName("Oferta Soja {$season} (SinAgro)")->setSeason($season)->setCulture('Soja')
            ->setCurrency('BRL')->setValidFrom($today->modify('-1 month'))->setValidTo($today->modify('+6 months'))
            ->setRegionals(['GR - Goiás'])->setPaymentModalities(['A_VISTA', 'A_PRAZO'])
            ->setPhases($seed['offer']['phases'])->setPriceList($priceList)
            ->setDescription('Importada da planilha "Oferta SinAgro Soja_24_25_infos.xlsm" — parâmetros e catalisadores idênticos.');
        foreach ($seed['offer']['items'] as $k => $it) {
            $item = (new OfferItem())->applyValues($it)->setSortOrder($k);
            if ($it['productId']) {
                $item->setProduct($products[$it['productId']]);
            }
            $offer->addItem($item);
        }
        $offer->setStatus(Offer::STATUS_ATIVA);
        $this->em->persist($offer);

        $users = [
            ['pricing@zeus.demo', 'ROLE_PRICING', 'DN', 'Pricing'],
            ['rtv@zeus.demo', 'ROLE_COMERCIAL', 'RTV/ATV', 'Consultor RTV'],
            ['grv@zeus.demo', 'ROLE_APROVADOR', 'GRV', 'Gerente Regional'],
        ];
        $owner = null;
        foreach ($users as [$email, $role, $profile, $name]) {
            $u = $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? new User();
            $u->setEmail($email)->setRoles([$role])->setName($name)->setCompany($company)->setPricingProfile($profiles[$profile]);
            $u->setPassword($this->hasher->hashPassword($u, 'zeus'));
            $this->em->persist($u);
            $owner = $role === 'ROLE_COMERCIAL' ? $u : $owner;
        }

        $demo = $seed['demoClient'];
        $client = (new Client())->setCompany($company)->setName($demo['name'])->setRegional('GR - Goiás')->setState('GO')
            ->setSegment($demo['segment'], Client::SEGMENT_SOURCE_MANUAL)->setOwner($owner);
        foreach ($demo['areaByCulture'] as $culture => $area) {
            $client->addCropArea((new ClientCropArea())->setSeason($season)->setCulture($culture)->setAreaHa((float) $area));
        }
        $this->em->persist($client);

        $this->em->flush();
        $io->success(sprintf('Demo pronta: empresa %s, safra %s, %d produtos, oferta #%d. Logins: pricing@ / rtv@ / grv@zeus.demo (senha "zeus").',
            self::SLUG, $season, \count($products), $offer->getId()));
        return Command::SUCCESS;
    }
}
