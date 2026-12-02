#!/usr/bin/env python3
"""
Artifact "Futura Tintas — Novos clientes" (HTML único com os dados embutidos) → arquivos do Futura Tools.

    python3 tools/futura/extract_artifact.py "Futura_Tintas___Novos_clientes.html"

Gera em data/futura/ (FORA do git — tem cliente, custo e contato de lojas):
  catalogo.json         199 produtos: preço de referência SEM ICMS, custo, linha, litros, nº de pedidos
  politica.json         PIS/COFINS, fator de ICMS por UF, margem mínima/ideal do pedido, índice de preço
                        por tipo de loja × porte × região ("desconto por tamanho que já damos hoje"),
                        regra da massa (desconto livre até 50% pago pelo resto do pedido)
  kits.json             kits de entrada por tipo × porte × região (opções, itens, desconto da massa)
  carteira.json         clientes com situação de recompra (Abastecido / Hora de ligar / Risco de parar /
                        Comprou 1 vez), vendedor, município (IBGE) e — quando achado na base do CNPJ —
                        tipo de loja, porte, CNPJ (raiz) e capital
  mercado/painel.json   resumo, UFs, regiões imediatas, municípios (potencial, vendas, oportunidade…), GeoJSON
  mercado/lojas/<cod>.json   lojas do CNPJ por município (só abre quando a tela pede)
  mercado/redes.json    raiz do CNPJ → lojas da rede em todos os municípios

Unidade dos volumes do artifact: MIL LITROS (a tela converte para galões de 3,6 L).
"""
from __future__ import annotations

import argparse
import base64
import json
import re
import sys
import zlib
from collections import defaultdict
from pathlib import Path

PORTE_TIPOS = {'T': 'T', 'M': 'M', 'A': 'AT', 'B': 'AM', 'S': 'S', 'F': 'F'}
REGUF = {'RO': 'N', 'AC': 'N', 'AM': 'N', 'RR': 'N', 'PA': 'N', 'AP': 'N', 'TO': 'N',
         'MA': 'NE', 'PI': 'NE', 'CE': 'NE', 'RN': 'NE', 'PB': 'NE', 'PE': 'NE', 'AL': 'NE', 'SE': 'NE', 'BA': 'NE',
         'MG': 'SE', 'ES': 'SE', 'RJ': 'SE', 'SP': 'SE', 'PR': 'S', 'SC': 'S', 'RS': 'S',
         'MS': 'CO', 'MT': 'CO', 'GO': 'CO', 'DF': 'CO'}
# Do código do artifact (PAREDE_F e ehLatex): linhas de látex de parede; lata = 17 L ou mais.
LATEX_LINES = [304, 323, 106, 313, 314, 330, 332, 417]
MASSA = '302BL'


def script(html: str, sid: str) -> str:
    m = re.search(r'<script[^>]*id="' + re.escape(sid) + r'"[^>]*>(.*?)</script>', html, re.S)
    if not m:
        sys.exit(f'Bloco {sid} não encontrado no HTML — é o artifact certo?')
    return m.group(1).strip()


def rows(t: dict) -> list[dict]:
    return [dict(zip(t['k'], v)) for v in t['v']]


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('html', type=Path)
    ap.add_argument('--saida', type=Path, default=Path(__file__).resolve().parents[2] / 'data' / 'futura')
    a = ap.parse_args()
    html = a.html.read_text(encoding='utf-8')
    D = json.loads(script(html, 'dados'))
    out: Path = a.saida
    (out / 'mercado' / 'lojas').mkdir(parents=True, exist_ok=True)

    # ── catálogo e política
    cat = D['sim']['cat']
    catalogo = [{
        'code': g, 'name': v[0], 'unitLetter': v[1], 'package': v[2], 'priceRef': v[3], 'cost': v[4],
        'line': v[5], 'liters': v[6], 'orders': v[7],
        'latex': v[5] in LATEX_LINES and v[6] >= 17,
    } for g, v in sorted(cat.items())]
    kits = D['kit']
    porte_index = {k: v['i'] for k, v in kits['kits'].items()}
    politica = {
        'pisCofinsPct': round(D['sim']['pc'] * 100, 4),
        'icmsFactorByUf': kits['fuf'],
        'icmsFactorDefault': 1.075,
        'minOrderMarginPct': 25.0,
        'idealOrderMarginPct': 30.0,
        'priceIndex': porte_index,                       # chave: tipo (T|M) + porte (1..3) + região (N, NE, CO, SE, S)
        'regionByUf': REGUF,
        'freeDiscountProducts': {MASSA: 50.0},           # massa: até 50%, em degraus de 5%, se o pedido segurar a margem
        'latexLines': LATEX_LINES,
        'shareTarget': D['k']['alvo'],
        'source': {'period': D['k']['per'] + '/2026', 'months': D['k']['nmes'], 'annualFactor': D['k']['fator']},
    }

    # ── kits de entrada (o artifact guarda [nome, desc. massa recomendado, máximo, itens [[g, q, preço]], latas por balde])
    kits_out = {}
    for key, k in kits['kits'].items():
        kits_out[key] = {
            'storeType': key[0], 'porte': int(key[1]), 'region': key[2:], 'similarClients': k['n'],
            'basis': {'br': 'mesmo tipo e porte', 'reg': 'mesmo tipo, porte e região'}.get(k['v'], 'mesmo tipo de loja'),
            'priceIndex': k['i'],
            'options': [{'name': o[0], 'massaDiscountPct': round(o[1] * 100, 2), 'massaMaxDiscountPct': round(o[2] * 100, 2),
                         'items': [{'code': g, 'qty': q, 'unitPrice': pu} for g, q, pu in o[3]], 'latexPerBalde': o[4]}
                        for o in k['o']],
        }

    # ── mercado
    cid = rows(D['cid'])
    by_index = {i: c['cod'] for i, c in enumerate(cid)}
    painel = {'k': D['k'], 'ufs': D['ufs'], 'reg': D['reg'], 'cid': D['cid'], 'geo': D['geo'],
              'unit': 'mil litros', 'fonteLojas': D['lojas']['fonte']}

    # ── lojas do CNPJ, por município; e a ligação loja ↔ cliente Futura (pos da carteira)
    ordem = json.loads(script(html, 'lj-ordem'))
    cli = rows(D['cli'])
    pos_to_cli = {c['pos']: c for c in cli}
    store_of_cli: dict[int, dict] = {}
    redes: dict[str, list] = defaultdict(list)
    total = 0
    for uf in ordem:
        S = json.loads(zlib.decompress(base64.b64decode(script(html, 'lj-' + uf)), -15))
        start = 0
        for j in range(0, len(S['c']), 2):
            cod, n = S['c'][j], S['c'][j + 1]
            lojas = []
            for i in range(start, start + n):
                l = {
                    'nome': S['n'][i], 'cnpj': S['j'][i], 'tipo': PORTE_TIPOS.get(S['t'][i], S['t'][i]), 'porte': int(S['p'][i]),
                    'capital': S['k'][i] * 1000, 'rede': S['r'][i], 'filial': int(S['f'][i]), 'endereco': S['e'][i],
                    'bairro': S['bd'][S['b'][i]], 'cep': S['z'][i], 'fone1': S['f1'][i], 'fone2': S['f2'][i],
                    'email': S['m'][i], 'clientePos': S['q'][i] or None, 'perto': S['x'][i] or None,
                }
                lojas.append(l)
                if l['clientePos'] and l['clientePos'] not in store_of_cli:
                    store_of_cli[l['clientePos']] = l
                if l['rede'] > 1 and l['cnpj']:
                    redes[l['cnpj']].append([cod, l['nome'], l['endereco'], l['tipo']])
            (out / 'mercado' / 'lojas' / f'{cod}.json').write_text(json.dumps(lojas, ensure_ascii=False, separators=(',', ':')))
            start += n
            total += n

    carteira = []
    for c in cli:
        s = store_of_cli.get(c['pos'])
        carteira.append({
            'erpCode': c['cliente'], 'name': c['nome'], 'cityCode': by_index[c['ci']], 'negotiator': c['vendedor'],
            'volumeMilL8m': c['litros_8m_mil_L'], 'purchaseStatus': c['situacao'], 'rank': c['pos'],
            'storeType': s['tipo'] if s and s['tipo'] in ('T', 'M') else None, 'porte': s['porte'] if s else None,
            'cnpjRoot': s['cnpj'] if s else None, 'capital': s['capital'] if s else None,
        })

    w = lambda p, o: (out / p).write_text(json.dumps(o, ensure_ascii=False, separators=(',', ':')))
    w('catalogo.json', catalogo)
    w('politica.json', politica)
    w('kits.json', kits_out)
    w('carteira.json', carteira)
    w('mercado/painel.json', painel)
    w('mercado/redes.json', redes)
    achados = sum(1 for c in carteira if c['porte'])
    print(f'{out}: {len(catalogo)} produtos, {len(kits_out)} kits, {len(cid)} municípios, {total} lojas, '
          f'{len(carteira)} clientes na carteira ({achados} ligados a uma loja do CNPJ), {len(redes)} redes')


if __name__ == '__main__':
    main()
