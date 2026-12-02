<?php

namespace App\Tests\Pricing;

use App\Pricing\FluxoAprovacao;
use PHPUnit\Framework\TestCase;

/** Caminho de aprovação: alçada, exceção (quem aprova), margem e fechamento. */
class FluxoAprovacaoTest extends TestCase
{
    private const ROLES = [
        ['code' => 'NEGOCIADOR', 'name' => 'Negociador', 'exceptionCapPct' => 0],
        ['code' => 'SUPERVISOR', 'name' => 'Supervisor', 'exceptionCapPct' => 2],
        ['code' => 'GERENTE', 'name' => 'Gerente', 'exceptionCapPct' => 4],
        ['code' => 'DIRETOR', 'name' => 'Diretor', 'exceptionCapPct' => 8],
    ];

    private function result(float $negociado, array $issues = [], string $margem = 'OK', float $excecao = 0): array
    {
        return [
            'lines' => [['listPrice' => 100.0, 'floorPrice' => 90.0, 'negotiatedPrice' => $negociado, 'volume' => 10]],
            'totals' => ['list' => 1000.0, 'floor' => 900.0, 'negotiated' => $negociado * 10],
            'issues' => $issues, 'orderMargin' => ['status' => $margem], 'context' => ['exceptionPct' => $excecao],
        ];
    }

    private function estado(array $f, string $key): string
    {
        return array_values(array_filter($f['etapas'], static fn ($e) => $e['key'] === $key))[0]['estado'];
    }

    public function testDentroDaAlcadaPodeFechar(): void
    {
        $f = FluxoAprovacao::montar($this->result(92), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO');
        $this->assertTrue($f['podeFechar']);
        $this->assertSame('pulado', $this->estado($f, 'excecao'));
        $this->assertSame('atual', $this->estado($f, 'fechar'));
    }

    public function testExcecaoVaiParaQuemTemLimite(): void
    {
        $piso = [['code' => 'PRECO_ABAIXO_PISO', 'message' => 'X: abaixo do piso']];
        // 3% abaixo do piso: supervisor (2%) não cobre, gerente (4%) cobre
        $f = FluxoAprovacao::montar($this->result(87, $piso), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO');
        $this->assertTrue($f['precisaExcecao']);
        $this->assertSame(3.0, $f['excecaoPct']);
        $this->assertSame('GERENTE', $f['aprovador']['code']);
        $this->assertFalse($f['podeFechar']);
        $this->assertSame('atual', $this->estado($f, 'excecao'));

        // 1,5%: supervisor basta
        $this->assertSame('SUPERVISOR', FluxoAprovacao::montar($this->result(88.5, $piso), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO')['aprovador']['code']);
        // gerente pedindo 3%: só o diretor (acima dele) aprova
        $this->assertSame('DIRETOR', FluxoAprovacao::montar($this->result(87, $piso), self::ROLES, 'GERENTE', 'EM_NEGOCIACAO')['aprovador']['code']);
        // 12%: ninguém aprova
        $f = FluxoAprovacao::montar($this->result(78, $piso), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO');
        $this->assertNull($f['aprovador']);
        $this->assertSame('bloqueado', $this->estado($f, 'excecao'));
    }

    public function testAguardandoEAprovada(): void
    {
        $piso = [['code' => 'PRECO_ABAIXO_PISO', 'message' => 'X']];
        $f = FluxoAprovacao::montar($this->result(87, $piso), self::ROLES, 'NEGOCIADOR', 'AGUARDANDO_AJUSTE', ['status' => 'PENDENTE', 'requestedPct' => 3]);
        $this->assertSame('aguardando', $this->estado($f, 'excecao'));
        // aprovada: o motor recalcula com a exceção e as pendências somem
        $f = FluxoAprovacao::montar($this->result(87, [], 'OK', 3), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO', ['status' => 'APROVADO', 'decidedBy' => 'gerente@x']);
        $this->assertSame('feito', $this->estado($f, 'excecao'));
        $this->assertTrue($f['podeFechar']);
    }

    public function testCorrigirBloqueiaEMargemPedeExcecao(): void
    {
        $f = FluxoAprovacao::montar($this->result(95, [['code' => 'SEM_VOLUME', 'message' => 'Nenhum produto com volume']]), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO');
        $this->assertFalse($f['podeFechar']);
        $this->assertFalse($f['precisaExcecao']);
        $this->assertSame(['Nenhum produto com volume'], $f['corrigir']);

        $f = FluxoAprovacao::montar($this->result(95, [['code' => 'MARGEM_PEDIDO_ABAIXO', 'message' => 'margem']], 'ABAIXO'), self::ROLES, 'NEGOCIADOR', 'EM_NEGOCIACAO');
        $this->assertTrue($f['precisaExcecao']);
        $this->assertSame('SUPERVISOR', $f['aprovador']['code']);
        $this->assertSame('atencao', $this->estado($f, 'margem'));
    }

    public function testFechadaENaoSalva(): void
    {
        $f = FluxoAprovacao::montar($this->result(92), self::ROLES, 'NEGOCIADOR', 'ENVIADA', null, ['by' => 'Ana', 'at' => '2026-12-02T17:00:00-03:00']);
        $this->assertSame('feito', $this->estado($f, 'fechar'));
        $this->assertFalse($f['podeFechar']);
        $f = FluxoAprovacao::montar($this->result(92), self::ROLES, 'NEGOCIADOR', null);
        $this->assertSame('atual', $this->estado($f, 'proposta'));
        $this->assertFalse($f['podeFechar']);
    }
}
