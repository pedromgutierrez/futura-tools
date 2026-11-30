<?php

namespace App\Command;

use App\Entity\Company;
use App\Entity\PricingProfile;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Cria/atualiza um usuário. Uso:
 *   app:create-user email senha ROLE_PRICING --company=sinova-demo --profile=DN
 */
#[AsCommand(name: 'app:create-user', description: 'Cria um usuário (login JWT)')]
class CreateUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'E-mail (login)')
            ->addArgument('password', InputArgument::REQUIRED, 'Senha')
            ->addArgument('role', InputArgument::OPTIONAL, 'ROLE_ADMIN | ROLE_PRICING | ROLE_APROVADOR | ROLE_COMERCIAL', 'ROLE_ADMIN')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Slug da empresa (vazio = operador do hub)')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Nome do perfil de negociação (ex.: DN, RTV/ATV)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = (string) $input->getArgument('email');
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? new User();
        $user->setEmail($email)->setRoles([(string) $input->getArgument('role')]);
        $user->setPassword($this->hasher->hashPassword($user, (string) $input->getArgument('password')));

        if ($slug = $input->getOption('company')) {
            $company = $this->em->getRepository(Company::class)->findOneBy(['slug' => $slug]);
            if (!$company) {
                $io->error("Empresa {$slug} não existe.");
                return Command::FAILURE;
            }
            $user->setCompany($company);
            if ($name = $input->getOption('profile')) {
                $user->setPricingProfile($this->em->getRepository(PricingProfile::class)->findOneBy(['company' => $company, 'name' => $name]));
            }
        }
        $this->em->persist($user);
        $this->em->flush();
        $io->success(sprintf('Usuário %s pronto. Token em POST /api/login_check.', $email));
        return Command::SUCCESS;
    }
}
