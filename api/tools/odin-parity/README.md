# Paridade com a planilha Odin

Gera `tests/Pricing/fixtures/odin-planilha.json` a partir da `.xlsm` original.

1. Exportar as fórmulas da aba Oferta (`Oferta.f.txt`, 1 célula por linha: `COORD\tFÓRMULA`) — usadas para detectar os vínculos de volume ("venda casada" manual).
2. `python3 lo_calc.py <planilha.xlsm> scenarios.json out.json` — sobe o LibreOffice headless, aplica cada cenário (células alteradas), recalcula e despeja as faixas das abas.
3. `ODIN_FORMULAS=Oferta.f.txt python3 build_fixtures.py out.json ../../tests/Pricing/fixtures/odin-planilha.json`

Para incluir um cenário, acrescente um item em `scenarios.json` (`set`: lista de `[aba, célula, valor]`).
