#!/usr/bin/env python3
"""
Histórico de compras por cliente (planilha "Vendas_<ano>.xlsx") → data/futura/compras.json (fora do git).
Alimenta a FICHA DO CLIENTE (abas Resumo, Compras e Oportunidades).

    python3 tools/futura/build_compras.py Vendas_2026.xlsx

Para cada cliente (código ERP):
  - série mensal em galões (todos os meses do período, zero onde não comprou);
  - mix por segmento de portfólio (TINTAS, COMPLEMENTOS, TEXTURAS…) e os 15 produtos mais comprados;
  - pedidos, ticket médio (gal/pedido), intervalo médio entre pedidos, primeira e última compra;
  - oportunidades (cross-sell): produtos que >= 40% dos clientes PARECIDOS compram e ele não.
    "Parecido" = mesma faixa de volume (quintil do volume anualizado). Volume de referência = mediana
    anualizada desses clientes no produto.
"""
from __future__ import annotations

import argparse
import json
import sys
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
from build_seed import classify, line_name, load  # noqa: E402

PENETRACAO_MIN = 0.40
MAX_PRODUTOS = 15
MAX_OPORTUNIDADES = 8


def build(df: pd.DataFrame, source: str) -> dict:
    df = df[df['data'].notna()].copy()
    df['produto'] = df['sku'].str.split('-').str[0]
    df['mes'] = df['data'].dt.strftime('%Y-%m')
    start, end = df['data'].min(), df['data'].max()
    meses = pd.period_range(start.to_period('M'), end.to_period('M'), freq='M').strftime('%Y-%m').tolist()
    anual = 12 / len(meses)

    nomes, portf = {}, {}
    for code, g in df.groupby('produto'):
        nomes[code] = line_name(sorted(g['descricao'].unique()))
        portf[code] = classify(nomes[code])[1]
    df['portfolio'] = df['produto'].map(portf)

    vol = df.groupby('cliente')['galoes'].sum() * anual
    faixa = pd.qcut(vol.rank(method='first'), 5, labels=False) if len(vol) >= 5 else pd.Series(0, index=vol.index)
    por_prod = df.groupby(['cliente', 'produto'])['galoes'].sum() * anual
    compra = por_prod.unstack(fill_value=0)

    # penetração e mediana por faixa
    ref: dict[int, list[tuple[str, float, float]]] = {}
    for f in sorted(set(faixa)):
        membros = faixa[faixa == f].index
        sub = compra.loc[membros]
        pen = (sub > 0).mean()
        cand = pen[pen >= PENETRACAO_MIN].sort_values(ascending=False)
        ref[int(f)] = [(p, float(pen[p]), float(sub.loc[sub[p] > 0, p].median())) for p in cand.index]

    clientes = {}
    for code, g in df.groupby('cliente'):
        serie = g.groupby('mes')['galoes'].sum()
        pedidos = g.drop_duplicates('pedido').sort_values('data')
        datas = pedidos['data'].drop_duplicates().sort_values()
        intervalo = float(datas.diff().dt.days.dropna().mean()) if len(datas) > 1 else None
        total = float(g['galoes'].sum())
        prods = g.groupby('produto').agg(gal=('galoes', 'sum'), pedidos=('pedido', 'nunique'), ultima=('data', 'max'))
        prods = prods.sort_values('gal', ascending=False)
        comprados = set(prods.index)
        f = int(faixa[code])
        clientes[code] = {
            'faixa': f + 1,
            'pedidos': int(g['pedido'].nunique()),
            'volumeGal': round(total, 1),
            'volumeGal12m': round(total * anual, 1),
            'ticketGal': round(total / max(1, g['pedido'].nunique()), 1),
            'intervaloDias': round(intervalo) if intervalo is not None else None,
            'primeira': g['data'].min().strftime('%Y-%m-%d'),
            'ultima': g['data'].max().strftime('%Y-%m-%d'),
            'serie': [round(float(serie.get(m, 0.0)), 1) for m in meses],
            'mix': {k: round(float(v), 1) for k, v in g.groupby('portfolio')['galoes'].sum().sort_values(ascending=False).items()},
            'produtos': [{'code': p, 'name': nomes[p], 'portfolio': portf[p], 'gal': round(float(r.gal), 1),
                          'pedidos': int(r.pedidos), 'ultima': r.ultima.strftime('%Y-%m-%d')}
                         for p, r in prods.head(MAX_PRODUTOS).iterrows()],
            'oportunidades': [{'code': p, 'name': nomes[p], 'portfolio': portf[p], 'penetracaoPct': round(pen * 100),
                               'volumeRefGal12m': round(med, 1)}
                              for p, pen, med in ref[f] if p not in comprados][:MAX_OPORTUNIDADES],
        }

    return {
        'generatedAt': datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
        'source': {'file': source, 'from': start.strftime('%Y-%m-%d'), 'to': end.strftime('%Y-%m-%d'), 'unit': 'galão'},
        'meses': meses,
        'clientes': clientes,
    }


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('planilha', type=Path)
    ap.add_argument('--saida', type=Path, default=Path(__file__).resolve().parents[2] / 'data' / 'futura' / 'compras.json')
    a = ap.parse_args()
    out = build(load(a.planilha), a.planilha.name)
    a.saida.parent.mkdir(parents=True, exist_ok=True)
    a.saida.write_text(json.dumps(out, ensure_ascii=False, separators=(',', ':')))
    n_op = sum(1 for c in out['clientes'].values() if c['oportunidades'])
    print(f"{a.saida}: {len(out['clientes'])} clientes, {len(out['meses'])} meses; {n_op} com oportunidades de cross-sell")


if __name__ == '__main__':
    main()
