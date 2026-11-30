"""Converte os dumps do LibreOffice (planilha Odin recalculada) em fixtures do motor Zeus.

Cada fixture = {name, input: PriceOfferInput, expected: {...por slot...}}.
Inputs e expected vêm do MESMO recálculo, então o teste verifica se o motor
reproduz a planilha célula a célula.
"""
import json, sys, datetime

def col(L):
    n = 0
    for ch in L: n = n * 26 + (ord(ch) - 64)
    return n

def rng(d, key):
    return d["ranges"][key]

def cell(arr, top_row, left_col, r, c):
    return arr[r - top_row][col(c) - left_col] if isinstance(c, str) else arr[r - top_row][c - left_col]

def num(v):
    if v in ("", None): return 0.0
    try: return float(v)
    except (TypeError, ValueError): return 0.0

def serial_to_iso(v):
    return (datetime.date(1899, 12, 30) + datetime.timedelta(days=int(round(float(v))))).isoformat()

AMI_GROUP = {"Distribuidor": "DISTRIBUIDOR", "RTV/ATV C2C3C4": "RTV", "RTV GC": "RTV",
             "GRV C2C3C4": "GRV", "GRV GC": "GRV"}

import re
def row_slot(ro):
    f, k = (ro - 20) // 16 + 1, (ro - 20) % 16
    return f"F{f}C{k + 1}" if k < 5 else f"F{f}P#{k - 4}"

def volume_links(formula_dump):
    """Detecta os 'ajustes manuais' de volume (venda casada) nas fórmulas da aba Oferta."""
    links = {}
    for line in open(formula_dump):
        m = re.match(r"(AK|AL|AM)(\d+)\t(.*)", line.rstrip("\n"))
        if not m: continue
        c, r, f = m.group(1), int(m.group(2)), m.group(3)
        if not (20 <= r <= 336) or (r - 20) % 16 >= 12: continue
        L = links.setdefault(row_slot(r), {})
        if c == "AK" and (mm := re.fullmatch(r"=AQ(\d+)", f)):
            L["minFromFinalVolumeOf"] = row_slot(int(mm.group(1)))
        elif c == "AL" and (mm := re.search(r"Oferta!AL(\d+)", f)):
            L["suggestedFromSuggestedOf"] = row_slot(int(mm.group(1)))
        elif c == "AM" and (mm := re.fullmatch(r"=AS(\d+)%\*AF\1\*AG" + str(r) + r"\*([0-9.]+)", f)):
            L["maxFromShareOf"] = {"slot": row_slot(int(mm.group(1))), "factor": float(mm.group(2))}
    return {k: v for k, v in links.items() if v}

LINKS = volume_links("" + __import__("os").environ.get("ODIN_FORMULAS", "odin_src/xl/Oferta.f.txt") + "")

def build(scn):
    of = rng(scn, "Oferta!A1:FZ340"); so = rng(scn, "SetUp Oferta!A1:ED262")
    po = rng(scn, "SetUp P&O!A1:R101"); fg = rng(scn, "Fonte Geral!A1040:CH1112")
    ni = rng(scn, "Info Negociacao!A1:R25"); sg = rng(scn, "SetUp Geral!A1:L30")
    O = lambda r, c: cell(of, 1, 1, r, c); SO = lambda r, c: cell(so, 1, 1, r, c)
    PO = lambda r, c: cell(po, 1, 1, r, c); FG = lambda r, c: cell(fg, 1040, 1, r, c)
    NI = lambda r, c: cell(ni, 1, 1, r, c); SG = lambda r, c: cell(sg, 1, 1, r, c)

    mode = "INDIVIDUAL" if SG(1, "J") == "Individual" else "COLETIVO"
    currency = SG(4, "B")
    segment = NI(4, "C"); role = NI(6, "C")
    payment = "A_VISTA" if str(NI(16, "F")).strip().lower() == "$ a vista" else "A_PRAZO"

    # perfis de usuário (Fonte Geral AD:AE)
    share = {}
    for r in range(1047, 1054):
        if FG(r, "AD"): share[FG(r, "AD")] = num(FG(r, "AE"))
    user = {"name": role, "amiGroup": AMI_GROUP.get(role, "DN"), "maxIndividualAdjustmentSharePct": share.get(role, 100)}

    matrix = []
    for r in range(1047, 1109):
        key = FG(r, "O")
        if not key: continue
        seg, cls = key.rsplit(" ", 1)
        matrix.append({"segment": seg, "productClass": cls,
            "maxAdjustmentPct": num(FG(r, "P")), "initialIndividualAdjustmentSharePct": num(FG(r, "Q")),
            "maxCollectiveAdjustmentPct": num(FG(r, "S")), "collectiveOverPricePct": num(FG(r, "T")),
            "initialCollectiveAdjustmentSharePct": num(FG(r, "U")),
            "amiPct": {"DISTRIBUIDOR": num(FG(r, "Y")), "RTV": num(FG(r, "Z")), "GRV": num(FG(r, "AA")), "DN": num(FG(r, "AB"))},
            "cashDiscountPct": num(FG(r, "AC"))})

    products = []
    for r in range(2, 102):
        name = PO(r, "A")
        if not name or any(p["productId"] == name for p in products): continue  # VLOOKUP usa a 1ª ocorrência
        pkg = num(PO(r, "H")) if segment == "C3" else num(PO(r, "G"))
        products.append({"productId": name, "name": name, "unit": PO(r, "D"), "productClass": PO(r, "E"),
            "packageMultiple": pkg, "listPrice": num(PO(r, "M")),
            "floorPrice": num(PO(r, "Q")) if currency == "US$" else num(PO(r, "R")),
            "offerBaseDiscountPct": num(PO(r, "N")), "offerMinDiscountPct": num(PO(r, "O")), "offerMaxDiscountPct": num(PO(r, "P"))})

    phases, items, expected, inputs = [], [], {}, []
    for f in range(1, 21):
        base_so = 2 + (f - 1) * 13; base_of = 20 + (f - 1) * 16
        cg = SO(base_so, "B")
        phases.append({"phase": f, "name": SO(base_so, "C") or f"F{f}", "cultureGroup": cg or ""})
        for k in range(12):
            rs, ro = base_so + k, base_of + k
            pos = k + 1 if k < 5 else None
            slot = f"F{f}C{pos}" if pos else f"F{f}P#{k - 4}"
            prod = SO(rs, "D") or None
            cat, tot = {}, {}
            for g in range(1, 21):
                for c in range(1, 6):
                    v = num(SO(rs, 15 + (g - 1) * 6 + (c - 1)))
                    if v: cat[f"F{g}C{c}"] = v
                v = num(SO(rs, 15 + (g - 1) * 6 + 5))
                if v: tot[str(g)] = v
            # Planilha: "MS% Mínimo" (AH) é o PISO DE VOLUME → msOfferPct no Zeus; gatilho (msMinPct) não existia.
            items.append({"slot": slot, "phase": f, "position": pos, "productId": prod,
                "adoptionPct": num(O(ro, "AD")), "usePct": num(O(ro, "AE")), "dose": num(O(ro, "AG")),
                "msOfferPct": num(O(ro, "AH")), "msMinPct": 0.0, "msObjectivePct": num(O(ro, "AI")), "msMaxPct": num(O(ro, "AJ")),
                "selfFactorPct": num(SO(rs, "N")), "catalystFactorsPct": cat, "phaseTotalFactorsPct": tot,
                **({"volumeLinks": LINKS[slot]} if slot in LINKS else {})})
            inputs.append({"slot": slot, "volume": num(O(ro, "I")), "individualAdjustmentPct": num(O(ro, "W"))})
            e = {"treatedAreaPotential": O(ro, "AF"), "volumeMin": O(ro, "AK"), "volumeSuggested": O(ro, "AL"),
                 "volumePotential": O(ro, "AM"), "msDeviationPct": O(ro, "AT"), "catalystIndexPct": O(ro, "FN")}
            if prod:
                e.update({"volumeFinal": O(ro, "AQ"), "msRealPct": O(ro, "AS"), "listPriceAtDue": O(ro, "R"),
                    "minPrice": O(ro, "S"), "clientPrice": O(ro, "T"), "initialCollectivePrice": O(ro, "U"),
                    "calculatedUnitPrice": O(ro, "AB"), "offerDiscountPct": O(ro, "FT"), "offerPrice": O(ro, "FW"),
                    "totalWithoutOffer": O(ro, "FV"), "totalWithOffer": O(ro, "FX")})
            expected[slot] = {k2: num(v) for k2, v in e.items()}
        expected[f"Total F{f}"] = {"msDeviationPts": num(O(base_of + 12, "AT"))}

    area = {}
    for r in range(13, 17):
        if NI(r, "B"): area[NI(r, "B")] = num(NI(r, "C"))
    culture = NI(13, "F")
    offset = 0
    for r in range(1047, 1059):
        if FG(r, "CG") == culture: offset = num(FG(r, "CH"))
    context = {"segment": segment, "user": user, "mode": mode, "payment": payment,
        "dueDate": serial_to_iso(NI(15, "H")),
        "financial": {"monthlyInterestPct": num(SG(7, "F")) * 100, "interestStartDate": serial_to_iso(NI(17, "G")),
                      "cultureDaysOffset": offset},
        "areaByCultureGroup": area, "approvedCollectiveAdjustmentPct": next((v for sh, c, v in scn.get("set", []) if sh == "Oferta" and c == "GB361"), 0)}
    offer = {"id": "sinagro-soja-2425", "name": SG(1, "B"), "safra": SG(6, "B"), "culture": "Soja", "phases": phases, "items": items}
    return {"name": scn["name"],
            "input": {"offer": offer, "products": products, "matrix": matrix, "context": context, "items": inputs},
            "expected": {"items": expected, "interestPct": num(NI(17, "H")) * 100,
                         "totalWithoutOffer": num(O(337, "FV")), "totalWithOffer": num(O(337, "FX"))}}

if __name__ == "__main__":
    print("vínculos de volume detectados:", LINKS)
    data = json.load(open(sys.argv[1]))
    out = [build(s) for s in data]
    json.dump(out, open(sys.argv[2], "w"), ensure_ascii=False)
    for f in out:
        c = f["input"]["context"]
        print(f["name"], c["mode"], c["segment"], c["user"]["name"], c["payment"], c["dueDate"],
              "juros%", round(f["expected"]["interestPct"], 4), "total", round(f["expected"]["totalWithOffer"], 2))
