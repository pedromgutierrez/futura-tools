<?php

namespace App\Pricing\Futura;

/**
 * KITS DE ENTRADA da Futura (artifact "Novos clientes", aba "Kit de entrada"): o 1º pedido sugerido
 * para uma loja nova, por tipo de loja (T = tintas, M = material de construção) × porte (1..3) ×
 * região (N, NE, CO, SE, S). Cada kit tem opções (Recomendado, Entrada leve, Linha completa,
 * Premium, Econômico) montadas com o que compram clientes parecidos.
 *
 * Lógica comercial do artifact: os produtos normais vão no "preço normal do porte" (sem desconto —
 * "depois não dá para subir o preço"); a MASSA entra com desconto forte (recomendado/máximo da
 * opção) para a marca chegar à loja, e o resto do pedido paga a diferença na margem do pedido.
 *
 * Aqui é só a regra pura: achar o kit do perfil e transformar a opção em linhas de venda
 * transacional ({productId, volume, discountPct}) para o simulador.
 */
final class EntryKits
{
    /**
     * @param array<string, array<string, mixed>> $kits kits.json (extract_artifact.py)
     * @return array<string, mixed>|null
     */
    public static function forProfile(array $kits, ?string $storeType, ?int $porte, ?string $region): ?array
    {
        $t = $storeType === 'M' ? 'M' : 'T';
        $p = $porte >= 1 && $porte <= 3 ? $porte : 1;
        if (!$region) {
            return null;
        }
        $kit = $kits[$t . $p . $region] ?? null;
        return $kit === null ? null : ['key' => $t . $p . $region, 'assumed' => ['storeType' => $storeType !== $t || $storeType === null, 'porte' => $porte !== $p]] + $kit;
    }

    /**
     * Opção do kit → linhas de VT. Produtos sem preço na lista vigente ficam em `missing`.
     *
     * @param array<string, mixed> $option
     * @param array<string, int|string> $productIdByCode só os produtos que estão na lista de preços
     * @param list<string> $freeDiscountCodes produtos de desconto livre (massa)
     * @return array{lines: list<array{productId: string, code: string, volume: float, discountPct: float}>, missing: list<string>}
     */
    public static function toLines(array $option, array $productIdByCode, array $freeDiscountCodes, bool $useMax = false): array
    {
        $lines = [];
        $missing = [];
        foreach ($option['items'] as $it) {
            if (!isset($productIdByCode[$it['code']])) {
                $missing[] = $it['code'];
                continue;
            }
            $free = \in_array($it['code'], $freeDiscountCodes, true);
            $lines[] = [
                'productId' => (string) $productIdByCode[$it['code']],
                'code' => $it['code'],
                'volume' => (float) $it['qty'],
                'discountPct' => $free ? (float) ($useMax ? $option['massaMaxDiscountPct'] : $option['massaDiscountPct']) : 0.0,
            ];
        }
        return ['lines' => $lines, 'missing' => $missing];
    }
}
