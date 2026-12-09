# Emissão direta pelo Portal Nacional da NFS-e

> 09/12/2026. Complementa a [spec principal](2026-08-11-notas-helpflux-design.md):
> o que ela diz sobre domínio, API dos SaaS e retorno continua valendo. Aqui
> está só o segundo gateway.

## 1. Por quê

O plano gratuito da Notaas emite 20 notas por mês, e o pago custa R$ 100 por
mês. A HelpFlux é o único prestador, em Santa Maria de Jetibá-ES, que é
conveniada ao Ambiente Nacional. Toda nota nossa pode ir direto para a Sefin
Nacional, que não cobra por nota. O CNPJ já emite pelo emissor web do portal,
então o cadastro está ativo.

## 2. Decisões

1. **Segundo gateway, ao lado da Notaas.** `notas.emissor` grava, na criação,
   qual gateway emite a nota (`notaas` ou `nacional`). Consulta, reenvio e
   cancelamento passam sempre pelo gateway da nota (`Emissores::para`).
2. **Nunca trocar de gateway no meio.** Falha do portal deixa a nota em
   processando, para a reconciliação; ela não vai para a Notaas. Os dois usam
   séries de DPS diferentes, o portal não reconhece a repetição, e o mesmo
   serviço sairia em duas notas.
3. **Notas novas** vão pelo gateway de `FISCAL_EMISSOR` (`notaas` ou
   `nacional`); `fake` continua vencendo tudo nos testes e no E2E. Exceção: o
   tomador com CNPJ alfanumérico vai pela Notaas enquanto o nacional estiver no
   leiaute 1.01, cujo esquema só aceita CNPJ numérico.
4. **Leiaute 1.01**, no endereço `SefinNacional`. O 1.02 (NT 009) entrou em
   produção em 08/12/2026 num endereço próprio (`/v2`), e o 1.01 segue até uma
   data que ainda será anunciada. É o leiaute das nossas notas reais e o que a
   Notaas usa. A troca para o 1.02 é outro trabalho.
5. **Idempotência pelo id da DPS.** A série é nossa (`NACIONAL_SERIE`, padrão
   00001; a faixa de aplicativo próprio vai de 00001 a 49999; a Notaas usa a
   01608 e o emissor web a 70000) e o número sai de uma sequência no banco. O
   id da DPS vai em `chave_idempotencia` e o XML assinado em `corpo_enviado`,
   os dois gravados ANTES do envio, como na Notaas. O portal recusa a mesma
   DPS duas vezes (E0014), e `GET /dps/{id}` devolve a chave da nota que ela
   gerou.
6. **`notaas_invoice_id` vira `id_no_emissor`.** Na Notaas é o invoiceId; no
   nacional, a chave de acesso. É o elo com o emissor para consultar e
   cancelar.
7. **A emissão é síncrona.** O `POST /nfse` devolve a NFS-e (201) ou a recusa
   (400). Não há webhook. Sem resposta (rede, 5xx, 403 do certificado), a nota
   fica em processando e a reconciliação reenvia: primeiro pergunta
   `GET /dps/{id}`, e só manda o mesmo XML de novo se a DPS não gerou nota.
8. **Documentos.** O XML da NFS-e vem na resposta e fica guardado no
   `storage`. O DANFSe vem do ADN (`GET /danfse/{chave}`); se ele falhar, a
   nota fica emitida sem PDF e a reconciliação (ou o "Buscar PDF") tenta de
   novo. Os dois são servidos por uma rota assinada sem validade, porque os
   SaaS mandam o link por e-mail ao cliente.
9. **Cancelamento** é o evento 101101, assinado, em
   `POST /nfse/{chave}/eventos`. Também é síncrono.
10. **Certificado A1** num `.pfx` fora do repositório, legível só pelo
    usuário do app; a senha no `.env` (`NACIONAL_CERTIFICADO_SENHA`). Ele
    assina o XML e autentica a conexão (TLS mútuo). A lista do admin avisa a
    partir de 30 dias do vencimento.
11. **O contador do plano da Notaas** conta só as notas da Notaas.

## 3. A DPS (regras do Anexo I que pesam aqui)

- Prestador: só CNPJ e `regTrib` (`opSimpNac` 3, `regApTribSN` 1,
  `regEspTrib` 0). A situação no Simples precisa bater com o cadastro (E0160).
- **Sem `pAliq`.** ME/EPP que apura pelo Simples, com convênio ativo e ISS
  não retido, não pode informar a alíquota (E0625). Os 2,01% do perfil são
  só da Notaas.
- O grupo IBS/CBS exige o NBS em `cServ` (E0322).
- `dhEmi` não pode ser posterior ao processamento (E0008), e a competência
  não pode ser posterior a `dhEmi` (E0015).
- Sem prefixo de namespace (E1228), em UTF-8 (E1229). Assinatura XMLDSig
  envelopada sobre o `infDPS`: C14N, RSA-SHA256, SHA-256, como na NFS-e real
  nº 32.

## 4. Testes e validação

- Nenhum teste fala com o portal: `Http::preventStrayRequests`, certificado
  autoassinado gerado no teste e o XML validado contra o XSD oficial 1.01
  (`resources/nacional/xsd/1.01`).
- A produção restrita (homologação, sem validade jurídica) só é usada pelo
  comando manual `nacional:testar`, que se recusa a falar com a produção.
- Antes de virar `FISCAL_EMISSOR=nacional`: emitir, consultar, baixar o
  DANFSe e cancelar na produção restrita; depois, a primeira nota real
  comparada campo a campo com o gabarito do portal (CLAUDE.md).

## 5. Fora do escopo

Substituição de NFS-e, DANFSe gerado por nós, leiaute 1.02, tomador
estrangeiro, gateway por aplicação.
