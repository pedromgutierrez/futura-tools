<?php

namespace App\Tests\Pricing;

use App\Pricing\Futura\EntryKits;
use PHPUnit\Framework\TestCase;

/** Kits de entrada (artifact "Novos clientes") → perfil do cliente e linhas da venda transacional. */
final class FuturaKitsTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function kits(): array
    {
        $opcao = static fn (string $nome, float $rec, float $max) => ['name' => $nome, 'massaDiscountPct' => $rec, 'massaMaxDiscountPct' => $max,
            'items' => [['code' => '304LT', 'qty' => 23, 'unitPrice' => 131.22], ['code' => '302BL', 'qty' => 19, 'unitPrice' => 36.16], ['code' => '777XX', 'qty' => 1, 'unitPrice' => 1]],
            'latexPerBalde' => 2];
        return [
            'T1SE' => ['storeType' => 'T', 'porte' => 1, 'region' => 'SE', 'options' => [$opcao('Recomendado', 35, 50)]],
            'M3NE' => ['storeType' => 'M', 'porte' => 3, 'region' => 'NE', 'options' => [$opcao('Econômico', 50, 50)]],
        ];
    }

    public function testKitPeloPerfil(): void
    {
        $k = EntryKits::forProfile($this->kits(), 'M', 3, 'NE');
        $this->assertSame('M3NE', $k['key']);
        $this->assertFalse($k['assumed']['storeType']);
        // sem perfil: assume loja de tintas, microempresa — e avisa
        $k = EntryKits::forProfile($this->kits(), null, null, 'SE');
        $this->assertSame('T1SE', $k['key']);
        $this->assertTrue($k['assumed']['storeType']);
        $this->assertTrue($k['assumed']['porte']);
        $this->assertNull(EntryKits::forProfile($this->kits(), 'T', 1, null));   // sem UF/região
        $this->assertNull(EntryKits::forProfile($this->kits(), 'T', 2, 'SE'));   // combinação sem kit
    }

    public function testOpcaoViraLinhasDaVendaTransacional(): void
    {
        $op = $this->kits()['T1SE']['options'][0];
        $r = EntryKits::toLines($op, ['304LT' => 7, '302BL' => 9], ['302BL']);
        $this->assertSame([
            ['productId' => '7', 'code' => '304LT', 'volume' => 23.0, 'discountPct' => 0.0],   // látex no preço normal do porte
            ['productId' => '9', 'code' => '302BL', 'volume' => 19.0, 'discountPct' => 35.0],  // massa com o desconto recomendado
        ], $r['lines']);
        $this->assertSame(['777XX'], $r['missing']);                                          // fora da lista de preços
        $this->assertSame(50.0, EntryKits::toLines($op, ['302BL' => 9], ['302BL'], true)['lines'][0]['discountPct']);
    }
}
