<?php

namespace App\Futura;

/**
 * Ficha do cliente (Futura): junta o cadastro, o histórico de compras (data/futura/compras.json,
 * tools/futura/build_compras.py), as negociações no sistema e a loja no CNPJ (mapa de mercado).
 *
 * Função pura: o controller busca os dados e esta classe só calcula os indicadores.
 *  - recompra: dias desde a última compra × intervalo médio entre pedidos
 *      (≤ 1,0× EM_DIA · ≤ 1,5× HORA_DE_LIGAR · acima disso ATRASADO; sem intervalo = SEM_HISTORICO);
 *  - tendência: últimos 3 meses × 3 anteriores (± 15% muda o sinal);
 *  - mix em % do volume.
 */
final class FichaCliente
{
    public const EM_DIA = 'EM_DIA';
    public const HORA_DE_LIGAR = 'HORA_DE_LIGAR';
    public const ATRASADO = 'ATRASADO';
    public const SEM_HISTORICO = 'SEM_HISTORICO';

    /**
     * @param array<string, mixed>|null $compras entrada do cliente em compras.json (null = sem histórico)
     * @param list<string> $meses meses da série (YYYY-MM)
     * @param list<array<string, mixed>> $negociacoes resumos das negociações
     * @param list<array<string, mixed>> $lojas lojas do município (mapa), para achar a do CNPJ
     * @return array<string, mixed>
     */
    public static function montar(array $cliente, ?array $compras, array $meses, array $negociacoes, array $lojas, \DateTimeImmutable $hoje): array
    {
        $raiz = $cliente['document'] ? substr(preg_replace('/\D/', '', (string) $cliente['document']), 0, 8) : null;
        $loja = null;
        if ($raiz) {
            foreach ($lojas as $l) {
                if (($l['cnpj'] ?? null) === $raiz) {
                    $loja = $l;
                    break;
                }
            }
        }
        return [
            'cliente' => $cliente,
            'compras' => $compras ? self::compras($compras, $meses, $hoje) : null,
            'negociacoes' => $negociacoes,
            'resumoNegociacoes' => self::resumoNegociacoes($negociacoes),
            'loja' => $loja,
        ];
    }

    /** @return array<string, mixed> */
    private static function compras(array $c, array $meses, \DateTimeImmutable $hoje): array
    {
        $dias = $c['ultima'] ? (int) (new \DateTimeImmutable($c['ultima']))->diff($hoje)->format('%r%a') : null;
        $intervalo = $c['intervaloDias'] ?? null;
        $recompra = self::SEM_HISTORICO;
        if ($intervalo && $dias !== null) {
            $r = $dias / max(1, $intervalo);
            $recompra = $r <= 1.0 ? self::EM_DIA : ($r <= 1.5 ? self::HORA_DE_LIGAR : self::ATRASADO);
        }
        $serie = $c['serie'] ?? [];
        $ult = array_sum(array_slice($serie, -3));
        $ant = array_sum(array_slice($serie, -6, 3));
        $tend = $ant > 0 ? round(($ult / $ant - 1) * 100, 1) : null;
        $total = array_sum($c['mix'] ?? []) ?: 1.0;
        $mix = [];
        foreach ($c['mix'] ?? [] as $k => $v) {
            $mix[] = ['portfolio' => $k, 'gal' => $v, 'pct' => round($v / $total * 100, 1)];
        }
        return [
            'faixa' => $c['faixa'] ?? null,
            'pedidos' => $c['pedidos'], 'volumeGal' => $c['volumeGal'], 'volumeGal12m' => $c['volumeGal12m'],
            'ticketGal' => $c['ticketGal'], 'intervaloDias' => $intervalo,
            'primeira' => $c['primeira'], 'ultima' => $c['ultima'], 'diasDesdeUltima' => $dias,
            'recompra' => $recompra,
            'tendenciaPct' => $tend,
            'tendencia' => $tend === null ? null : ($tend > 15 ? 'ALTA' : ($tend < -15 ? 'QUEDA' : 'ESTAVEL')),
            'serie' => array_map(static fn ($m, $v) => ['mes' => $m, 'gal' => (float) ($v ?? 0)], $meses, array_pad($serie, count($meses), 0)),
            'mix' => $mix,
            'produtos' => $c['produtos'] ?? [],
            'oportunidades' => $c['oportunidades'] ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private static function resumoNegociacoes(array $negs): array
    {
        $porStatus = [];
        $enviado = 0.0;
        foreach ($negs as $n) {
            $porStatus[$n['status']] = ($porStatus[$n['status']] ?? 0) + 1;
            if ($n['status'] === 'ENVIADA') {
                $enviado += (float) ($n['negotiatedTotal'] ?? 0);
            }
        }
        return ['total' => count($negs), 'porStatus' => $porStatus, 'valorEnviado' => round($enviado, 2),
            'ultima' => $negs[0]['createdAt'] ?? null];
    }
}
