# DANFSe gerado aqui

O que o `app/Services/Emissor/Nacional/Danfse` usa para desenhar o DANFSe das
notas do Portal Nacional igual ao da Notaas. A API de DANFSe do ADN está
suspensa desde a NT 008 v1.02 (03/08/2026): quem emite gera o próprio.

| arquivo | o que é | de onde veio | licença |
|---|---|---|---|
| `fontes/LiberationSans-*.ttf` | a fonte do DANFSe da Notaas | Liberation Fonts 2.1.5 | OFL 1.1 (`fontes/LICENSE`) |
| `metricas.php` | larguras, pares de kerning (GPOS) e métricas verticais das três TTF | gerado por `ferramentas/gerar-metricas.py` | |
| `municipios.php` | código IBGE => [nome, UF] | `ibge-cities.ts` do @notaas/danfse-viewer 1.0.13 | MIT (`LICENSE-danfse-viewer`) |
| `logo-nfse.png` | o logo da NFS-e do cabeçalho | `logo.ts` do @notaas/danfse-viewer, idêntico ao do PDF da Notaas | MIT |
| `icc/sGrey-v4.icc`, `icc/sRGB-v4.icc` | os perfis de cor que o Typst embute | Compact ICC Profiles (saucecontrol), iguais byte a byte aos do PDF da Notaas | CC0 1.0 |

As regras dos campos (`DadosDoDanfse`) e a estrutura dos blocos
(`DesenhoDoDanfse`) são portadas do `parser.ts` e do `builder.ts` do mesmo
pacote, MIT, Copyright (c) 2026 we.digi / Notaas.

## Como saber se continua igual

As medidas do desenho saíram do PDF que a Notaas gerou para a nota 73 (Typst
0.15.1, 07/12/2026). O `DanfseTest` confere as posições numa NFS-e fictícia
com a mesma estrutura. Para comparar com um PDF novo da Notaas, gere o nosso
do XML da mesma nota e compare pixel a pixel (PyMuPDF a 300 ou 600 dpi): na
73, a 600 dpi, não sobrou pixel diferente. No poppler (`pdftoppm`) sobram 6
pixels, de 11 níveis no máximo, na borda dos fundos cinza; `pdftotext
-layout` sai idêntico.

O PDF segue o do Typst também por dentro, porque cada leitor arredonda de um
jeito: larguras da fonte com casas no `/W`, espaçamento da chave em ajustes
do `TJ` (sem `Tc`), QR desenhado em módulos com a escala na matriz, cores
nos perfis ICC e coordenadas com quatro casas (com seis, o MuPDF piora).

A Notaas trocou a fonte entre 05/12 e 07/12/2026 (Liberation Sans 1.07 para
2.1). Uma nota dela de antes disso difere de leve no desenho das letras, não
na posição.

## Regerar as métricas

Só se a fonte mudar. Com o fontTools:

```bash
python -I resources/danfse/ferramentas/gerar-metricas.py resources/danfse/fontes resources/danfse/metricas.php
```
