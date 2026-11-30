<?php

namespace App\Command;

use App\Entity\Company;
use App\Entity\User;
use App\Pricing\Demo\DemoCompanyBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Carrega a empresa de DEMONSTRAÇÃO no modelo v2 (especificação v2), com a taxonomia sugerida do
 * Odin e os PREÇOS REAIS da planilha SinAgro Soja 24/25 (25 produtos):
 *  - configuração da empresa: padrão sugerido, benefício à vista por célula;
 *  - matriz 6 segmentos × 6 classes (C1, C2 e VIP com os ajustes máximos da planilha; demais
 *    interpolados), ajuste de partida = metade do máximo, autonomia Consultor 1 / Gerente 2 / Diretor 3;
 *  - oferta estruturada com itens, grupos por etapa do manejo e combos (próprio item, grupo da
 *    etapa e sementes como locomotiva). Os combos são ILUSTRATIVOS: a planilha não traz catalisadores
 *    e ainda não temos um exemplo real do Odin;
 *  - usuários pricing@, consultor@, gerente@ e diretor@zeus.demo (senha "zeus").
 *
 * As DATAS são deslocadas para hoje (vigência e início dos juros), senão a oferta nasceria vencida.
 */
#[AsCommand(name: 'app:zeus:seed-demo', description: 'Cria a empresa de demonstração (modelo v2, preços da planilha SinAgro Soja 24/25).')]
final class SeedDemoCommand extends Command
{
    private const SLUG = DemoCompanyBuilder::SLUG;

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
        $demo = DemoCompanyBuilder::build($seed, $today);
        foreach ($demo['persist'] as $e) {
            $this->em->persist($e);
        }
        $company = $demo['company'];
        $offer = $demo['offer'];

        $users = [
            ['pricing@zeus.demo', 'ROLE_PRICING', 'DIRETOR', 'Pricing'],
            ['consultor@zeus.demo', 'ROLE_COMERCIAL', 'CONSULTOR', 'Consultor'],
            ['gerente@zeus.demo', 'ROLE_COMERCIAL', 'GERENTE', 'Gerente Regional'],
            ['diretor@zeus.demo', 'ROLE_COMERCIAL', 'DIRETOR', 'Diretor de Negócios'],
        ];
        $owner = null;
        foreach ($users as [$email, $role, $papel, $name]) {
            $u = $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? new User();
            $u->setEmail($email)->setRoles([$role])->setName($name)->setCompany($company)->setCommercialRole($papel);
            $u->setPassword($this->hasher->hashPassword($u, 'zeus'));
            $this->em->persist($u);
            $owner = $papel === 'CONSULTOR' ? $u : $owner;
        }

        foreach ($demo['clients'] as $client) {
            $client->setOwner($owner);
            $this->em->persist($client);
        }

        $this->em->flush();
        $io->success(sprintf('Demo pronta: empresa %s, safra %s, %d produtos, oferta #%d com %d itens e %d grupos. Logins: pricing@ / consultor@ / gerente@ / diretor@zeus.demo (senha "zeus").',
            self::SLUG, $demo['season'], \count($demo['products']), $offer->getId(), $offer->getItems()->count(), \count($offer->getGroups())));
        return Command::SUCCESS;
    }
}
