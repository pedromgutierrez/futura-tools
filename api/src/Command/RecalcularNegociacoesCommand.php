<?php

namespace App\Command;

use App\Entity\Negotiation;
use App\Pricing\Engine\PricingException;
use App\Pricing\NegotiationCalculator;
use App\Repository\NegotiationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reprocessamento diário (Odin: "processamento diário às 2h"): toda negociação EM_NEGOCIACAO é
 * recalculada com lista de preços, matriz, oferta e perfil VIGENTES, mantendo o total negociado.
 * Se a oferta venceu, a negociação vira OFERTA_INVALIDA. Área não é reprocessada (regra do Odin).
 *
 * Agendamento: worker `worker-recalculo` do docker-compose (ou cron `0 2 * * *`).
 */
#[AsCommand(name: 'app:negociacoes:recalcular', description: 'Recalcula as negociações em aberto com as condições vigentes.')]
final class RecalcularNegociacoesCommand extends Command
{
    public function __construct(
        private readonly NegotiationRepository $repo,
        private readonly NegotiationCalculator $calc,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ok = $invalid = $erro = 0;
        foreach ($this->repo->emNegociacao() as $n) {
            /** @var Negotiation $n */
            try {
                $n->setResult($this->calc->recalculate($n));
                $ok++;
            } catch (PricingException $e) {
                if (str_contains($e->getMessage(), 'oferta inválida')) {
                    $n->setStatus(Negotiation::STATUS_OFERTA_INVALIDA);
                    $invalid++;
                } else {
                    $erro++;
                    $io->warning("Negociação #{$n->getId()}: {$e->getMessage()}");
                }
            }
        }
        $this->em->flush();
        $io->success("Recalculadas: {$ok} · oferta inválida: {$invalid} · com erro: {$erro}");
        return Command::SUCCESS;
    }
}
