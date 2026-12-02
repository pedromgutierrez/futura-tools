<?php

namespace App\Tests\Pricing;

use App\Futura\FichaCliente;
use PHPUnit\Framework\TestCase;

/** Ficha do cliente: recompra, tendência, mix e loja do CNPJ (dados sintéticos). */
class FichaClienteTest extends TestCase
{
    private const MESES = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'];

    private function compras(string $ultima, ?int $intervalo, array $serie): array
    {
        return ['faixa' => 3, 'pedidos' => 6, 'volumeGal' => 600.0, 'volumeGal12m' => 1200.0, 'ticketGal' => 100.0,
            'intervaloDias' => $intervalo, 'primeira' => '2026-01-05', 'ultima' => $ultima, 'serie' => $serie,
            'mix' => ['TINTAS' => 450.0, 'COMPLEMENTOS' => 150.0],
            'produtos' => [['code' => '106GL', 'name' => 'LATEX', 'gal' => 450.0]],
            'oportunidades' => [['code' => '302BL', 'name' => 'MASSA', 'penetracaoPct' => 70, 'volumeRefGal12m' => 40.0]]];
    }

    private function cliente(?string $doc = null): array
    {
        return ['id' => 1, 'name' => 'Revenda X', 'document' => $doc];
    }

    public function testRecompraETendencia(): void
    {
        $hoje = new \DateTimeImmutable('2026-07-01');
        $f = FichaCliente::montar($this->cliente(), $this->compras('2026-06-21', 20, [100, 100, 100, 150, 150, 150]), self::MESES, [], [], $hoje);
        $c = $f['compras'];
        $this->assertSame(10, $c['diasDesdeUltima']);
        $this->assertSame(FichaCliente::EM_DIA, $c['recompra']);
        $this->assertSame(50.0, $c['tendenciaPct']);
        $this->assertSame('ALTA', $c['tendencia']);
        $this->assertSame(75.0, $c['mix'][0]['pct']);
        $this->assertSame(6, count($c['serie']));
        $this->assertSame(['mes' => '2026-06', 'gal' => 150.0], $c['serie'][5]);

        $f = FichaCliente::montar($this->cliente(), $this->compras('2026-06-01', 20, [100, 100, 100, 100, 100, 100]), self::MESES, [], [], $hoje);
        $this->assertSame(FichaCliente::HORA_DE_LIGAR, $f['compras']['recompra']); // 30 dias ÷ 20 = 1,5×
        $this->assertSame('ESTAVEL', $f['compras']['tendencia']);

        $f = FichaCliente::montar($this->cliente(), $this->compras('2026-04-01', 20, [200, 200, 200, 50, 0, 0]), self::MESES, [], [], $hoje);
        $this->assertSame(FichaCliente::ATRASADO, $f['compras']['recompra']);
        $this->assertSame('QUEDA', $f['compras']['tendencia']);

        $f = FichaCliente::montar($this->cliente(), $this->compras('2026-04-01', null, [0, 0, 0, 0, 0, 100]), self::MESES, [], [], $hoje);
        $this->assertSame(FichaCliente::SEM_HISTORICO, $f['compras']['recompra']);
        $this->assertNull($f['compras']['tendenciaPct']);
    }

    public function testSemComprasELojaDoCnpj(): void
    {
        $lojas = [['nome' => 'Outra', 'cnpj' => '11111111'], ['nome' => 'A Loja', 'cnpj' => '02459473']];
        $negs = [['id' => 9, 'status' => 'ENVIADA', 'negotiatedTotal' => 1000.0, 'createdAt' => '2026-06-30'],
            ['id' => 8, 'status' => 'PERDIDA', 'negotiatedTotal' => 500.0, 'createdAt' => '2026-06-01']];
        $f = FichaCliente::montar($this->cliente('02.459.473/0001-10'), null, self::MESES, $negs, $lojas, new \DateTimeImmutable('2026-07-01'));
        $this->assertNull($f['compras']);
        $this->assertSame('A Loja', $f['loja']['nome']);
        $this->assertSame(['total' => 2, 'porStatus' => ['ENVIADA' => 1, 'PERDIDA' => 1], 'valorEnviado' => 1000.0, 'ultima' => '2026-06-30'], $f['resumoNegociacoes']);
        $this->assertNull(FichaCliente::montar($this->cliente(), null, [], [], $lojas, new \DateTimeImmutable())['loja']);
    }
}
