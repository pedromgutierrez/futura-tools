#!/usr/bin/env python3
"""
Base de vendas da Futura Tintas (planilha "Vendas_<ano>.xlsx", aba VEN<ano>) → seed JSON do Futura Tools.

    python3 tools/futura/build_seed.py Vendas_2026.xlsx                     # → data/futura/seed.json (fora do git)
    python3 tools/futura/build_seed.py Vendas_2026.xlsx --amostra 60 \
        --saida tests/Pricing/fixtures/futura-amostra.json                  # amostra ANONIMIZADA para os testes

Uma linha da planilha = um item de pedido (SKU). O que o seed guarda:
  - produtos = LINHA + EMBALAGEM (prefixo do código antes do "-": 106GL-01 → 106GL). As cores do mesmo
    prefixo ficam juntas (mesmo preço de lista, por hipótese — [confirmar] sobretaxa de cor forte);
  - classe e segmento de portfólio por palavra-chave do nome da linha (HIPÓTESE, ver CLASSES abaixo:
    o que não casar sai como STANDARD com classConfirmed = false);
  - galões por unidade = Galonagem ÷ Quantidade (LT = 5, BD ≈ 4,44, GL = 1, QT = 0,25);
  - clientes com volume do período e volume ANUALIZADO (base da segmentação por volume),
    negociador principal (código), UF e município.
A planilha NÃO tem preço, desconto nem custo: o seed não inventa nenhum.

A base real tem nome e telefone de clientes: o seed completo vai para data/futura/ (no .gitignore).
"""
from __future__ import annotations

import argparse
import json
import math
import re
import sys
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

import pandas as pd

COLS = {
    'Data Pedido': 'data', 'Pedido': 'pedido', 'Cliente': 'cliente', 'Nome cli': 'nome',
    'Cod. Prod': 'sku', 'Descricao': 'descricao', 'Quantidade': 'qtd', 'Embal': 'embal',
    'Galonagem': 'galoes', 'PESO BRUTO': 'peso', 'Nota Fiscal': 'nf', 'Data NF': 'data_nf',
    'Estado': 'uf', 'Municipio': 'municipio', 'Negociador': 'negociador',
}

# Palavra-chave no nome da linha → (classe, segmento de portfólio). A ordem importa: a primeira que casar vale.
# HIPÓTESE inicial a partir dos nomes — validar com o comercial da Futura.
CLASSES: list[tuple[str, str, str]] = [
    (r'\bMASSA\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'\bSELADOR\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'\bFUNDO\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'\bZARCAO\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'\bAGUARRAS\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'\bTRANSMIX\b', 'COMPLEMENTO', 'COMPLEMENTOS'),
    (r'TEXTURA|\bTEXT\b|ARENATO|RUSTICA|LISA VERSATIL|CIMENTO QUEIMADO|PROJETADA', 'ESPECIAL', 'TEXTURAS'),
    (r'FUTURIT|\bESM\b|ESMALTE|VERNIZ|ACAO DO TEMPO|ACAO TEMPO', 'ESPECIAL', 'ESMALTES'),
    (r'\bPISO\b|\bTELHA\b|\bGESSO\b|RESINA|IMPERMEABILIZ', 'ESPECIAL', 'ESPECIALIDADES'),
    (r'ABSOLUTO|\bTOQUE\b|\bPRM\b|PREMIUM', 'PREMIUM', 'TINTAS'),
    (r'SUPER RENDIMENTO|STANDARD|\bSTD\b', 'STANDARD', 'TINTAS'),
    (r'CORTEX|ECON', 'ECONOMICA', 'TINTAS'),
]


def classify(line_name: str) -> tuple[str, str, bool]:
    for pattern, cls, portfolio in CLASSES:
        if re.search(pattern, line_name):
            return cls, portfolio, True
    return 'STANDARD', 'TINTAS', False


def line_name(descriptions: list[str]) -> str:
    """Maior prefixo comum (em palavras) das descrições do mesmo código; com uma só, a própria descrição."""
    words = [d.split() for d in descriptions]
    common: list[str] = []
    for tokens in zip(*words):
        if len(set(tokens)) != 1:
            break
        common.append(tokens[0])
    return ' '.join(common) if common else descriptions[0]


def load(path: Path) -> pd.DataFrame:
    xl = pd.ExcelFile(path)
    sheet = next((s for s in xl.sheet_names if s.upper().startswith('VEN')), xl.sheet_names[0])
    df = xl.parse(sheet, dtype={'Cliente': str, 'Pedido': str, 'Cod. Prod': str, 'Nota Fiscal': str, 'Negociador': str})
    missing = [c for c in COLS if c not in df.columns]
    if missing:
        sys.exit(f'Colunas ausentes na aba {sheet}: {missing}')
    df = df.rename(columns=COLS)[list(COLS.values())]
    df['data'] = pd.to_datetime(df['data'], errors='coerce')
    df['data_nf'] = pd.to_datetime(df['data_nf'], errors='coerce', dayfirst=True)
    for c in ('cliente', 'nome', 'sku', 'descricao', 'embal', 'uf', 'municipio', 'negociador'):
        df[c] = df[c].astype(str).str.strip()
    return df


def build(df: pd.DataFrame, source: str) -> dict:
    start, end = df['data'].min(), df['data'].max()
    months = (end.year - start.year) * 12 + end.month - start.month + 1

    df['produto'] = df['sku'].str.split('-').str[0]
    products = []
    for code, g in df.groupby('produto'):
        name = line_name(sorted(g['descricao'].unique()))
        cls, portfolio, confirmed = classify(name)
        valid = g[g['qtd'] > 0]
        gpu = float((valid['galoes'] / valid['qtd']).median()) if len(valid) else 1.0
        products.append({
            'code': code, 'name': name, 'package': Counter(g['embal']).most_common(1)[0][0],
            'gallonsPerUnit': round(gpu, 4), 'productClass': cls, 'portfolioSegment': portfolio,
            'classConfirmed': confirmed, 'skus': int(g['sku'].nunique()),
            'volumeGal': round(float(g['galoes'].sum()), 2),
        })
    products.sort(key=lambda p: -p['volumeGal'])

    clients = []
    for code, g in df.groupby('cliente'):
        vol = float(g['galoes'].sum())
        clients.append({
            'erpCode': code, 'name': Counter(g['nome']).most_common(1)[0][0],
            'state': Counter(g['uf']).most_common(1)[0][0], 'city': Counter(g['municipio']).most_common(1)[0][0],
            'negotiator': Counter(g['negociador']).most_common(1)[0][0],
            'orders': int(g['pedido'].nunique()), 'monthsWithPurchase': int(g['data'].dt.to_period('M').nunique()),
            'volumeGal': round(vol, 2), 'volumeGal12m': round(vol * 12 / months, 2),
            'firstOrder': g['data'].min().strftime('%Y-%m-%d'), 'lastOrder': g['data'].max().strftime('%Y-%m-%d'),
        })
    clients.sort(key=lambda c: -c['volumeGal'])

    lead = (df.drop_duplicates('pedido')['data_nf'] - df.drop_duplicates('pedido')['data']).dt.days
    names_per_code = df.groupby('cliente')['nome'].nunique()
    unconfirmed = [p for p in products if not p['classConfirmed']]
    return {
        'generatedAt': datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
        'source': {'file': source, 'from': start.strftime('%Y-%m-%d'), 'to': end.strftime('%Y-%m-%d'),
                   'months': months, 'rows': int(len(df)), 'unit': 'galão'},
        'totals': {'volumeGal': round(float(df['galoes'].sum()), 2), 'orders': int(df['pedido'].nunique()),
                   'clients': len(clients), 'skus': int(df['sku'].nunique()), 'products': len(products)},
        'negotiators': sorted(df['negociador'].unique().tolist()),
        'dataQuality': {
            'rowsWithoutInvoice': int(df['nf'].isna().sum()),
            'volumeWithoutInvoiceGal': round(float(df.loc[df['nf'].isna(), 'galoes'].sum()), 2),
            'ordersWithNegativeLeadTime': int((lead < 0).sum()),
            'clientCodesWithSeveralNames': int((names_per_code > 1).sum()),
            'clientNamesWithSeveralCodes': int(df.groupby('nome')['cliente'].nunique().gt(1).sum()),
            'productsWithUnconfirmedClass': len(unconfirmed),
            'volumeWithUnconfirmedClassGal': round(sum(p['volumeGal'] for p in unconfirmed), 2),
        },
        'products': products,
        'clients': clients,
    }


def anonymize(seed: dict, n: int) -> dict:
    """Amostra estratificada por volume, sem nome, código ERP real nem município."""
    cs = seed['clients']
    step = max(1, math.floor(len(cs) / n))
    sample = cs[::step][:n]
    out = dict(seed)
    out['source'] = dict(seed['source'], file='amostra anonimizada')
    out['clients'] = [dict(c, erpCode=f'A{i:04d}', name=f'Revenda {i:03d}', city=None,
                           volumeGal=round(c['volumeGal'], -2), volumeGal12m=round(c['volumeGal12m'], -2))
                      for i, c in enumerate(sample, 1)]
    out['products'] = seed['products'][:40]
    out['negotiators'] = sorted({c['negotiator'] for c in out['clients']})
    return out


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('planilha', type=Path)
    ap.add_argument('--saida', type=Path, default=Path(__file__).resolve().parents[2] / 'data' / 'futura' / 'seed.json')
    ap.add_argument('--amostra', type=int, help='gera amostra anonimizada com N clientes')
    a = ap.parse_args()
    seed = build(load(a.planilha), a.planilha.name)
    if a.amostra:
        seed = anonymize(seed, a.amostra)
    a.saida.parent.mkdir(parents=True, exist_ok=True)
    a.saida.write_text(json.dumps(seed, ensure_ascii=False, indent=1))
    t, q = seed['totals'], seed['dataQuality']
    print(f"{a.saida}: {len(seed['clients'])} clientes, {len(seed['products'])} produtos, "
          f"{t['volumeGal']:,.0f} gal ({seed['source']['from']} → {seed['source']['to']}); "
          f"{q['productsWithUnconfirmedClass']} produtos com classe a confirmar")


if __name__ == '__main__':
    main()
