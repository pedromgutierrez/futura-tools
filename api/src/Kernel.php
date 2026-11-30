<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Fuso de NEGÓCIO da Workflow: horários de cobrança, prazos, datas exibidas e gravadas.
     *
     * Fixado na aplicação, e não no php.ini, porque o php.ini do servidor é compartilhado com
     * outros sites e está em `PRC` (UTC+8) — era por isso que as datas gravadas ficavam 11h à
     * frente de Brasília. O banco usa o mesmo fuso por conexão (doctrine.yaml, SET time_zone), para
     * que um NOW() do SQL e um `new \DateTime()` do PHP digam a mesma hora. Ver
     * docs/COBRANCA-DOCUMENTOS.md, "Fuso horário".
     */
    public const FUSO_DE_NEGOCIO = 'America/Sao_Paulo';

    public function __construct(string $environment, bool $debug)
    {
        date_default_timezone_set(self::FUSO_DE_NEGOCIO);
        parent::__construct($environment, $debug);
    }
}
