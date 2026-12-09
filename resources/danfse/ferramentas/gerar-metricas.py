# Gera resources/danfse/metricas.php a partir das TTF da Liberation Sans:
# avanço de cada caractere, pares de kerning (GPOS) e métricas verticais
# tipográficas, as mesmas que o Typst usa para posicionar as linhas.
# Uso: python -I gerar-metricas.py <pasta-das-ttf> <saida.php>
import sys
from fontTools.ttLib import TTFont

FAIXAS = [(0x20, 0x7E), (0xA0, 0x17F), (0x2010, 0x2027), (0x2030, 0x203A), (0x20AC, 0x20AC), (0x2122, 0x2122)]
ESTILOS = {'regular': 'LiberationSans-Regular.ttf', 'negrito': 'LiberationSans-Bold.ttf', 'italico': 'LiberationSans-Italic.ttf'}

def kerning(f):
    pares = {}
    for li in f['GPOS'].table.LookupList.Lookup:
        subs = li.SubTable
        if li.LookupType == 9:
            subs = [s.ExtSubTable for s in subs]
        elif li.LookupType != 2:
            continue
        for st in subs:
            if st.Format == 1:
                for g1, ps in zip(st.Coverage.glyphs, st.PairSet):
                    for pv in ps.PairValueRecord:
                        v = getattr(pv.Value1, 'XAdvance', 0) if pv.Value1 else 0
                        if v: pares.setdefault((g1, pv.SecondGlyph), v)
            elif st.Format == 2:
                c1, c2 = st.ClassDef1.classDefs, st.ClassDef2.classDefs
                for g1 in st.Coverage.glyphs:
                    for g2 in f.getGlyphOrder():
                        r = st.Class1Record[c1.get(g1, 0)].Class2Record[c2.get(g2, 0)]
                        v = getattr(r.Value1, 'XAdvance', 0) if r.Value1 else 0
                        if v: pares.setdefault((g1, g2), v)
    return pares

pasta, saida = sys.argv[1], sys.argv[2]
linhas = ['<?php', '', '// Gerado por resources/danfse/ferramentas/gerar-metricas.py a partir da', '// Liberation Sans 2.1.5 (resources/danfse/fontes). Não editar à mão.', '', 'return [']
for nome, arquivo in ESTILOS.items():
    f = TTFont(f'{pasta}/{arquivo}'); cmap = f.getBestCmap(); hmtx = f['hmtx']; os2 = f['OS/2']
    cps = [cp for a, b in FAIXAS for cp in range(a, b + 1) if cp in cmap]
    glifo = {cp: cmap[cp] for cp in cps}; cp_do_glifo = {}
    for cp, g in glifo.items(): cp_do_glifo.setdefault(g, []).append(cp)
    pares = kerning(f); k = {}
    for (g1, g2), v in pares.items():
        for a in cp_do_glifo.get(g1, []):
            for b in cp_do_glifo.get(g2, []):
                k.setdefault(a, {})[b] = v
    if nome == 'regular':
        linhas += [f"    'unidades' => {f['head'].unitsPerEm},", f"    'ascendente' => {os2.sTypoAscender},"]
    linhas.append(f"    '{nome}' => [")
    linhas.append(f"        'descendente' => {-os2.sTypoDescender},")
    linhas.append("        'larguras' => [" + ', '.join(f'{cp} => {hmtx[glifo[cp]][0]}' for cp in cps) + '],')
    linhas.append("        'kerning' => [")
    for a in sorted(k):
        linhas.append(f"            {a} => [" + ', '.join(f'{b} => {v}' for b, v in sorted(k[a].items())) + '],')
    linhas += ['        ],', '    ],']
    print(nome, len(cps), 'caracteres,', sum(len(v) for v in k.values()), 'pares')
linhas += ['];', '']
open(saida, 'w').write('\n'.join(linhas))
