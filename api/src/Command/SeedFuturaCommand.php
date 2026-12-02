<?php

namespace App\Command;

use App\Entity\Company;
use App\Entity\User;
use App\Pricing\Demo\FuturaCompanyBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Carrega a FUTURA TINTAS a partir do seed da base de vendas (ver FuturaCompanyBuilder):
 *   php tools/futura/build_seed.py Vendas_2026.xlsx      # gera data/futura/seed.json (fora do git)
 *   bin/console app:futura:seed                          # ou --amostra para a amostra anonimizada
 *
 * Clientes, produtos e segmentos são reais; preços, custos e matriz são DEMO até a Futura mandar a
 * tabela e a política comercial. Usuários: pricing@, negociador@, supervisor@, gerente@ e
 * diretor@futura.demo (senha "futura").
 */
#[AsCommand(name: 'app:futura:seed', description: 'Cria a Futura Tintas a partir da base de vendas (preços e matriz DEMO).')]
final class SeedFuturaCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('arquivo', null, InputOption::VALUE_REQUIRED, 'Seed JSON gerado por tools/futura/build_seed.py', 'data/futura/seed.json');
        $this->addOption('amostra', null, InputOption::VALUE_NONE, 'Usa a amostra anonimizada (tests/Pricing/fixtures/futura-amostra.json).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = $this->projectDir . '/' . ($input->getOption('amostra') ? 'tests/Pricing/fixtures/futura-amostra.json' : $input->getOption('arquivo'));
        if (!is_file($file)) {
            $io->error("Seed não encontrado: {$file}. Gere com tools/futura/build_seed.py ou use --amostra.");
            return Command::FAILURE;
        }
        if ($this->em->getRepository(Company::class)->findOneBy(['slug' => FuturaCompanyBuilder::SLUG])) {
            $io->warning('A Futura Tintas já existe. Para recriar, apague o banco de dev (docker compose down -v).');
            return Command::SUCCESS;
        }

        $seed = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
        $f = FuturaCompanyBuilder::build($seed, new \DateTimeImmutable('today'));
        foreach ($f['persist'] as $e) {
            $this->em->persist($e);
        }

        $owner = null;
        foreach ([
            ['pricing@futura.demo', 'ROLE_PRICING', 'DIRETOR', 'Pricing'],
            ['negociador@futura.demo', 'ROLE_COMERCIAL', 'NEGOCIADOR', 'Negociador'],
            ['supervisor@futura.demo', 'ROLE_COMERCIAL', 'SUPERVISOR', 'Supervisor'],
            ['gerente@futura.demo', 'ROLE_COMERCIAL', 'GERENTE', 'Gerente Comercial'],
            ['diretor@futura.demo', 'ROLE_COMERCIAL', 'DIRETOR', 'Diretor'],
        ] as [$email, $role, $papel, $name]) {
            $u = $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? new User();
            $u->setEmail($email)->setRoles([$role])->setName($name)->setCompany($f['company'])->setCommercialRole($papel);
            $u->setPassword($this->hasher->hashPassword($u, 'futura'));
            $this->em->persist($u);
            $owner = $papel === 'NEGOCIADOR' ? $u : $owner;
        }
        foreach ($f['clients'] as $c) {
            $this->em->persist($c->setOwner($owner));
        }
        $this->em->flush();

        $bySegment = array_count_values(array_map(static fn ($c) => (string) $c->getSegment(), $f['clients']));
        ksort($bySegment);
        $io->success(sprintf('Futura Tintas pronta (período %s): %d produtos, %d clientes (%s). Preços e matriz DEMO. Logins *@futura.demo, senha "futura".',
            $f['period'], \count($f['products']), \count($f['clients']),
            implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($bySegment), $bySegment))));
        return Command::SUCCESS;
    }
}
