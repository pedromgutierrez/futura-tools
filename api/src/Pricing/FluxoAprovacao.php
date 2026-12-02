<?php

namespace App\Pricing;

/**
 * Caminho que uma negociação percorre até virar pedido, para mostrar na tela:
 *
 *   1. Proposta montada (salva)
 *   2. Desconto dentro da alçada de quem negocia
 *   3. Exceção aprovada por <nível com limite suficiente>     (só se o desconto passar da alçada)
 *   4. Margem do pedido (mínima da política)
 *   5. Pedido fechado (preço travado, sai do recálculo noturno)
 *   6. Enviado ao ERP (quando houver a integração)
 *
 * Função pura sobre o resultado do motor: as pendências que se resolvem com EXCEÇÃO (preço/total
 * abaixo do piso, margem abaixo da mínima) são separadas das que o vendedor precisa CORRIGIR
 * (sem volume, vencimento no passado, embalagem, mínimo/máximo da campanha).
 */
final class FluxoAprovacao
{
    public const COM_EXCECAO = ['PRECO_ABAIXO_PISO', 'TOTAL_ABAIXO_PISO', 'MARGEM_PEDIDO_ABAIXO'];

    /**
     * @param array<string, mixed> $result resultado do motor (antes do redact)
     * @param list<array{code: string, name?: string, exceptionCapPct?: float}> $roles do mais baixo ao mais alto
     * @param array<string, mixed>|null $excecao último pedido de exceção {status, requestedPct, approvedPct, decidedBy, decidedAt, decisionReason}
     * @param array<string, mixed>|null $fechamento {by, at} quando o pedido foi fechado
     * @return array<string, mixed>
     */
    public static function montar(array $result, array $roles, ?string $papel, ?string $status, ?array $excecao = null, ?array $fechamento = null): array
    {
        $issues = $result['issues'] ?? [];
        $corrigir = array_values(array_map(static fn ($i) => $i['message'], array_filter($issues, static fn ($i) => !\in_array($i['code'], self::COM_EXCECAO, true))));
        $motivos = array_values(array_map(static fn ($i) => $i['message'], array_filter($issues, static fn ($i) => \in_array($i['code'], self::COM_EXCECAO, true))));
        $pct = self::excecaoNecessaria($result);
        $margemAbaixo = ($result['orderMargin']['status'] ?? null) === 'ABAIXO';
        $precisa = (bool) $motivos;

        // quem aprova: o primeiro nível ACIMA de quem negocia cujo limite cobre o % necessário
        $nivel = -1;
        foreach ($roles as $k => $r) {
            if ($r['code'] === $papel) {
                $nivel = $k;
            }
        }
        $aprovador = null;
        $acima = array_slice($roles, $nivel + 1);
        foreach ($acima as $r) {
            if ((float) ($r['exceptionCapPct'] ?? 0) + 1e-9 >= max($pct, 0.01)) {
                $aprovador = ['code' => $r['code'], 'name' => $r['name'] ?? $r['code'], 'capPct' => (float) ($r['exceptionCapPct'] ?? 0)];
                break;
            }
        }
        $aprovadaPct = $result['context']['exceptionPct'] ?? 0;
        $fechado = \in_array($status, ['ENVIADA', 'EM_APROVACAO'], true);
        $perdida = $status === 'PERDIDA';
        $aguardando = $status === 'AGUARDANDO_AJUSTE' || ($excecao['status'] ?? null) === 'PENDENTE';
        $reprovada = ($excecao['status'] ?? null) === 'REPROVADO';

        $etapas = [];
        $etapas[] = ['key' => 'proposta', 'titulo' => 'Proposta montada', 'estado' => $status ? 'feito' : 'atual',
            'detalhe' => $status ? 'salva no sistema' : 'salve para seguir'];

        $etapas[] = ['key' => 'alcada', 'titulo' => 'Desconto dentro da alçada', 'estado' => $fechado || !$precisa ? 'feito' : 'atencao',
            'detalhe' => $fechado || !$precisa
                ? ($aprovadaPct > 0 ? sprintf('com exceção de %s%% aprovada', self::n($aprovadaPct)) : 'sem precisar de aprovação')
                : ($pct > 0 ? sprintf('passa %s%% da sua alçada', self::n($pct)) : 'margem do pedido abaixo da mínima')];

        if ($precisa && !$fechado) {
            if ($aguardando) {
                $estado = 'aguardando';
                $det = sprintf('pedido de %s%% aguardando %s', self::n((float) ($excecao['requestedPct'] ?? $pct)), $aprovador['name'] ?? 'o nível acima');
            } elseif (!$aprovador) {
                $estado = 'bloqueado';
                $det = $acima ? 'acima do limite de todos os níveis: reduza o desconto' : 'não há nível acima do seu para aprovar';
            } else {
                $estado = $status ? 'atual' : 'pendente';
                $det = sprintf('pedir %s%% · aprova: %s (até %s%%)', self::n(max($pct, 0)), $aprovador['name'], self::n($aprovador['capPct']))
                    . ($reprovada ? ' · o último pedido foi reprovado' : '');
            }
            $etapas[] = ['key' => 'excecao', 'titulo' => 'Aprovação de exceção', 'estado' => $estado, 'detalhe' => $det, 'aprovador' => $aprovador];
        } elseif ($aprovadaPct > 0) {
            $etapas[] = ['key' => 'excecao', 'titulo' => 'Aprovação de exceção', 'estado' => 'feito',
                'detalhe' => sprintf('%s%% aprovada%s', self::n($aprovadaPct), !empty($excecao['decidedBy']) ? ' por ' . $excecao['decidedBy'] : '')];
        } else {
            $etapas[] = ['key' => 'excecao', 'titulo' => 'Aprovação de exceção', 'estado' => 'pulado', 'detalhe' => 'não é necessária'];
        }

        $om = $result['orderMargin'] ?? null;
        $etapas[] = ['key' => 'margem', 'titulo' => 'Margem do pedido', 'estado' => !$om ? 'pulado' : ($margemAbaixo ? 'atencao' : 'feito'),
            'detalhe' => !$om ? 'sem regra de margem' : ['OK' => 'dentro da margem', 'LIMITE' => 'no limite, mas aceita', 'ABAIXO' => 'abaixo da mínima: precisa de exceção ou ajuste'][$om['status']] ?? ''];

        $podeFechar = !$fechado && !$perdida && $status === 'EM_NEGOCIACAO' && !$corrigir && !$precisa;
        $etapas[] = ['key' => 'fechar', 'titulo' => 'Pedido fechado', 'estado' => $fechado ? 'feito' : ($podeFechar ? 'atual' : 'pendente'),
            'detalhe' => $fechado
                ? ('preço travado' . ($fechamento ? ' em ' . substr((string) $fechamento['at'], 8, 2) . '/' . substr((string) $fechamento['at'], 5, 2) . ' por ' . $fechamento['by'] : ''))
                : ($podeFechar ? 'pronto para fechar' : 'depois das etapas acima')];
        $etapas[] = ['key' => 'erp', 'titulo' => 'Enviado ao ERP', 'estado' => 'futuro', 'detalhe' => 'quando a integração existir'];

        if ($perdida) {
            foreach ($etapas as &$e) {
                if (!\in_array($e['estado'], ['feito', 'pulado'], true)) {
                    $e['estado'] = 'cancelado';
                }
            }
            unset($e);
        }

        return ['etapas' => $etapas, 'precisaExcecao' => $precisa, 'excecaoPct' => $precisa ? round($pct, 1) : 0.0, 'aprovador' => $aprovador,
            'motivos' => $motivos, 'corrigir' => $corrigir, 'podeFechar' => $podeFechar, 'fechado' => $fechado];
    }

    /** % sobre a tabela que falta para o preço negociado voltar ao piso (pior linha ou o total), arredondado para cima em 0,1. */
    public static function excecaoNecessaria(array $result): float
    {
        $pct = 0.0;
        foreach ($result['lines'] ?? [] as $l) {
            $list = (float) ($l['listPrice'] ?? 0);
            if ($list > 0 && isset($l['floorPrice'], $l['negotiatedPrice']) && $l['negotiatedPrice'] + 1e-9 < $l['floorPrice'] && ($l['volume'] ?? 0) > 0) {
                $pct = max($pct, ($l['floorPrice'] - $l['negotiatedPrice']) / $list * 100);
            }
        }
        $t = $result['totals'] ?? [];
        if (($t['list'] ?? 0) > 0 && isset($t['floor'], $t['negotiated']) && $t['negotiated'] + 1e-6 < $t['floor']) {
            $pct = max($pct, ($t['floor'] - $t['negotiated']) / $t['list'] * 100);
        }
        return $pct > 0 ? ceil($pct * 10 - 1e-9) / 10 : 0.0;
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');
    }
}
