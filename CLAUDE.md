# CLAUDE.md

Emissor de NFS-e da HelpFlux (notas.helpflux.com.br). Na prática um CNPJ só,
o da HELPFLUX SOLUCOES EM TECNOLOGIA LTDA (Santa Maria de Jetibá-ES, Simples
Nacional), que desde a fase 1 do multiempresa (10/12/2026) é a empresa nº 1
da tabela `empresas`
([desenho](docs/superpowers/specs/2026-12-10-multiempresa.md)). Várias
origens: a tela (nutrição e desenvolvimento, avulsas) e os
SaaS pela API (TreinaEdu e Hotel em Dia desde 13/10/2026). Dois caminhos até
a prefeitura, escolhidos por `FISCAL_EMISSOR` (ou pelo admin, na emissão
manual) e gravados em cada nota (`notas.emissor`): a Notaas, que assina por
nós, e o Portal Nacional direto
(desde 12/2026), com o certificado A1 da HelpFlux
([spec](docs/superpowers/specs/2026-12-09-emissao-direta-portal-nacional.md)).

A fonte da verdade sobre escopo, domínio e contrato da API é
[a spec](docs/superpowers/specs/2026-08-11-notas-helpflux-design.md). O estado
atual está no [README](README.md), e a produção em [docs/deploy.md](docs/deploy.md).

## Regras que não se quebram

- **Teste que emite nota de verdade é problema fiscal, não bug.** O emissor
  falso (`FISCAL_EMISSOR=fake`) é forçado no `phpunit.xml`, no CI e no E2E, com
  `NOTAAS_API_KEY` vazia. Nenhum caminho novo pode depender de chave real.
- **Código fiscal só sai do perfil da empresa** (tabela `perfis`,
  [Perfil](app/Models/Perfil.php)). Nunca do formulário nem do corpo da API:
  a tela escolhe entre os perfis da empresa, e a API recebe origem e perfil
  do cadastro da aplicação (`aplicacoes`). A chave do perfil (`software`)
  vale dentro da empresa; `Perfil::daEmpresa` e `Nota::perfilDeServico`
  nunca caem no da HelpFlux. Os três da HelpFlux vieram do
  `config/fiscal.php` em 10/12/2026 com os mesmos valores, e os gabaritos
  (`tests/Fixtures/dps` e `tests/Fixtures/notaas`, no `EmpresaNaDpsTest`)
  seguram as notas dela iguais.
- **A tupla IBS/CBS de um perfil só entra copiada de uma nota real** emitida no
  portal para o mesmo serviço e o mesmo prestador, e a nota vai na
  `procedencia` do perfil. Cada serviço tem a sua: software e
  desenvolvimento usam `000 / 000001 / 100501`, a nutrição usa
  `200 / 200029 / 030101`. Perfil novo fica sem o grupo até haver nota real.
- **A `aliquota` do perfil é o ISS (2,01%).** Os 6,00% do Simples Nacional são
  outro número e não entram no payload. Não trocar um pelo outro.
- **Toda mudança de estado passa por [FecharNota](app/Services/FecharNota.php)**:
  ela trava a linha, só deixa o estado andar pelos caminhos de `DESTINOS`
  (nada volta a `processando`, emitida só vai a cancelada, cancelada é
  final) e dispara o retorno ao SaaS. Para anexar PDF e XML sem mexer na
  situação, use `FecharNota::anexarDocumentos`.
- **Reenviar só com a mesma chave e o mesmo corpo.** Na Notaas, todo envio
  leva a `Idempotency-Key` de `Nota::chaveDeEnvio()` e o JSON guardado em
  `corpo_enviado`; no nacional, a chave é o id da DPS e o corpo é o XML
  assinado, e o reenvio pergunta antes por `GET /dps/{id}`. Nos dois, chave e
  corpo são gravados antes da requisição. A reconciliação e o
  "Verificar agora" reenviam a nota que ficou sem resposta pelo
  [ReenviarNota](app/Services/ReenviarNota.php), com a trava da nota, e só a
  que tem chave e menos de `Nota::HORAS_PARA_REENVIO`. Falha que não seja
  recusa da própria nota (5xx, 401, 403, 409, 429, rede) deixa a nota em
  processando. Nunca reenviar sem chave nem emitir de novo uma nota que já
  tem `id_no_emissor` (o invoiceId da Notaas ou a chave de acesso do
  nacional).
- **A nota não troca de gateway.** `Emissores::para` usa o `emissor` gravado
  na criação; consultar, reenviar ou cancelar por outro caminho emitiria a
  nota duas vezes (cada um tem a sua série de DPS). O falso vence tudo. No
  nacional vale o mesmo para o `leiaute` (1.02, ou 1.01 da reserva do E0657):
  depois do envio, tudo vai pelo endereço do leiaute gravado.
- **A nota recusada não volta.** Nota de SaaS recusada ganha outra pelo
  "Emitir de novo" (`EmitirDeNovo`, só o master): a nova herda os dados e a
  referência, e a recusada fica com `#recusada-<id>` no fim da referência.
  Nunca para nota com `id_no_emissor`.
- **O certificado A1 e a senha nunca entram no git, no chat nem em log.**
  O João troca pela aba Certificado (`TrocarCertificado`): ficam cifrados
  com o `APP_KEY` em `certificados_a1`, e o anterior perde arquivo e senha.
  `Certificado::ativo($empresa)` é o único jeito de pegar o certificado,
  um por empresa: o da aba vence o arquivo do `.env`, que é só alternativa
  e só da HelpFlux (outra empresa sem o dela não emite). Os testes geram um
  autoassinado na hora (`Tests\Concerns\FalaComPortalNacionalDeTeste`), com
  `Http::preventStrayRequests`; o `nacional:testar` só alcança a produção
  restrita e, desde que os perfis foram para o banco, precisa do MySQL
  (o `nacional:certificado` não).
- **O que cada usuário alcança sai de `Nota::visivelPara`** (escopo da
  consulta) e do Gate `gerir-nota`, que usa a mesma regra: o master
  (`papel = admin`, "Master" na tela) vê tudo; o emissor só as notas manuais
  com `criada_por` dele. Tela nova que lista, soma ou mexe em nota passa por
  eles (o painel e os clientes já atendidos também).
  Usuário não se apaga (as notas guardam a autora): se desativa
  (`desativado_em`), e o `BarraUsuarioDesativado` o tira da sessão.
- **Não há cadastro de clientes, e é de propósito** (15/12/2026, decisão do
  João): o "Cliente já atendido" é a última nota manual emitida de cada
  documento (`ClientesDasNotas`), no recorte do `visivelPara`. A busca é
  POST porque leva nome e CPF, que num GET ficariam no log do nginx. O
  "Copiar" da lista (parâmetro `repetir`, o nome antigo) só preenche o
  formulário: troca na descrição o mês da nota copiada ou o anterior
  (`MesDaDescricao`, que mostra cada troca e não mexe em data com dia nem
  em número de contrato) e sugere o emissor padrão, não o da original.
- **O mês da nota é o de Brasília** (`Nota::mesCorrente`), na tela e na API
  quando o SaaS não manda a `competencia`. O relógio do servidor é UTC, e
  com `now()` a nota das 21h à meia-noite do último dia saía no mês
  seguinte (corrigido em 15/12/2026).
- **A sessão só abre com o segundo fator** (11/12/2026, obrigatório para
  todos). A senha certa leva ao código do aplicativo autenticador, ainda
  sem autenticar (`LoginPendente`, 10 min); quem não ligou liga ali, só com
  a senha. O `DoisFatoresController` abre a sessão e grava nela a
  `DoisFatores::marca` (do segredo cifrado e do hash da senha), que o
  `ExigeDoisFatores` confere em toda tela: sessão sem ela (de antes do 2FA,
  ou de outro aparelho depois de trocar o aparelho, zerar ou trocar a
  senha) sai; quem muda a própria marca chama `DoisFatores::marcarSessao`.
  Não há "lembrar de mim". O segredo e os códigos de recuperação são
  cifrados com o `APP_KEY`, também na sessão; o mesmo código não vale duas
  vezes (`dois_fatores_ultimo_passo`, com a linha travada, e o `ligar`
  também trava). O limite de código errado é por usuário, cinco em 15 min e
  vinte no dia (`LoginPendente::tentar`), e conta a tentativa ANTES de
  conferir: contando depois, um erro no meio pulava a conta (a revisão
  achou o User-Agent com byte inválido derrubando o histórico). Gerar
  códigos e trocar de aparelho pedem a senha confirmada e o código atual. O
  código errado depois da senha certa fica em `acessos`, e o perfil avisa.
  Senha nova (pelo dono, pelo master ou pelo "esqueci") solta o limite.
  Quem perdeu o celular e os códigos: o master
  zera na aba Usuários (nunca o próprio nem o da plataforma) ou o
  `usuario:zerar-dois-fatores`. A senha tem 12 caracteres ou mais, e em
  produção não pode estar entre as vazadas (Have I Been Pwned, só o começo
  do hash). Nos testes o `actingAs` já marca a sessão (o `be` puro é a
  sessão sem o 2FA) e a fábrica nasce com o aplicativo ligado; o login
  inteiro está em `Tests\Concerns\EntraComDoisFatores`. No E2E o segredo é
  o do `E2ESeeder`, e cada usuário faz o login inteiro uma vez por rodada
  (`e2e/helpers/auth.ts`).
- **Cada empresa só alcança o que é dela, sem ninguém lembrar.** Nota,
  usuário, aplicação, certificado e perfil usam `PertenceAEmpresa`: toda consulta
  filtra pela `EmpresaAtual` (a do usuário logado ou a da aplicação da API)
  e o registro novo nasce nela. Modelo novo com dado de empresa usa o
  trait. Sem empresa atual (fila, reconciliação, webhook, link assinado) a
  consulta não filtra, e criar exige `EmpresaAtual::fixar` (os comandos
  `usuario:criar` e `aplicacoes:criar` têm `--empresa`, padrão 1; no
  tinker também). O emitente da DPS é `$nota->empresa`, nunca o
  `config('fiscal.prestador')`, que só serve à migração e aos comandos sem
  banco (`Empresa::principalMesmoSemBanco`). O `IsolamentoEntreEmpresasTest`
  percorre todas as rotas com login: rota com parâmetro novo precisa ser
  ensinada a ele. Desde a fase 2 também são da empresa o certificado A1
  (a aba, o aviso e o e-mail de cada uma vão só aos masters dela), a série
  da DPS (`empresas.serie_dps`), o contador e os perfis; sem nota (consulta pela
  chave), a empresa sai do CNPJ da chave (`ChaveDeAcesso::cnpj`). A Notaas
  é só da HelpFlux: a conta é dela e o prestador não vai no corpo, então a
  nota de outra empresa sairia lá com o CNPJ da HelpFlux. Fora dela,
  `Emissores` manda sempre pelo portal.
- **A plataforma cadastra, mas não vê nota de cliente** (11/12/2026, a
  proposta da decisão 7). A aba Empresas (`can:plataforma` e senha
  confirmada) cadastra empresa, perfis e o primeiro master; mostra dados da
  empresa, perfis, usuários e a situação do certificado, e de nota só
  "já emitiu" (`Empresa::temNotas`, que trava CNPJ, município e série).
  Só o primeiro master: com um ativo, criar outro com senha da plataforma
  seria o "entrar como" sem o cliente saber. Para ler ou criar registros
  de outra empresa ela usa `EmpresaAtual::dentroDe`; as contagens da
  lista e o `temNotas` dizem a empresa na consulta, como o
  `Certificado::registroEmUso`. A marca `plataforma` fica fora do
  Fillable, só vale para master ativo da HelpFlux
  (`User::ehDaPlataforma`) e só se liga pelo `usuario:plataforma`; na aba
  Usuários, outro master não troca o e-mail nem a senha de quem a tem. Tela
  nova da aba entra no `IsolamentoEntreEmpresasTest`, que confere o 403
  para quem não é e que quem é não vê nota da outra empresa. O cadastro
  confere no ADN, com o certificado da HelpFlux, o convênio do município
  (as duas adesões, como Santa Maria de Jetibá) e o cTribNac de cada
  perfil nos serviços do município; sem resposta do ADN, não cadastra. A
  empresa nasce ME/EPP do Simples, tudo pelo Simples, sem regime especial
  (3/1/0, decisão 5).
- **Comparar em tempo constante e nunca logar segredo.** A chave de API é
  guardada em hash e o segredo do retorno é cifrado; são segredos diferentes,
  com regras diferentes. Sem `NOTAAS_WEBHOOK_SECRET` o webhook recusa tudo,
  e nos testes o evento vai assinado (`Tests\Concerns\RecebeWebhookDaNotaas`).

## Armadilhas da Notaas (já pagas)

A Notaas **ignora em silêncio** campo com nome errado e cai no padrão do
projeto, sem erro nenhum. Todo nome de campo novo precisa ser conferido em
https://docs.notaas.com.br/endpoints antes de ir para o payload
([PayloadDaNota](app/Services/Emissor/PayloadDaNota.php)).

- O prestador não vai no corpo (E0120 se for).
- `tomador.endereco` exige `cidade` e `uf`.
- O NBS vai só com dígitos.
- O CNPJ do tomador pode ter letras (IN RFB 2.229/2024): limpe com
  `Documento::limpar`, nunca com `\D`. A Notaas aceita no Ambiente Nacional,
  que é o nosso; motor municipal legado responde 400.
- O local da prestação vai em `servico.localPrestacao`.
- A emissão e o cancelamento são assíncronos (202). O desfecho chega pelo
  webhook ou pela reconciliação (`notas:reconciliar`, a cada 5 min).
- A consulta de status só traz `pdfUrl`/`xmlUrl` quando `documentsCached=true`,
  e o `nfse.documents_ready` pode não vir. Por isso a reconciliação vai atrás
  da nota emitida sem documento no primeiro dia, e a lista tem "Buscar PDF".
- O número da nota (o do DANFSe, "69") não vem em campo próprio: está nas
  posições 24 a 36 da chave de acesso (`ChaveDeAcesso::numero`). O `nNFSe`
  do webhook é a chave com prefixo `NFS`, e o `numeroNfe` da consulta é o id
  da DPS com o mesmo prefixo; nenhum dos dois é o número.
- A `referencia` não desduplica: reenviar o `POST /emitir` sem a mesma
  `Idempotency-Key` emite outra nota. Com a mesma chave e o mesmo corpo vem
  202 com `idempotentReplay: true` e o invoiceId original; com corpo
  diferente, 409. Não há busca por referência, e os eventos do webhook não a
  trazem.
- O cancelamento recusado chega como `nfse.error` de uma nota emitida, e a
  consulta mostra `status: issued` com `cancelOutcome: rejected`. Não é erro
  da nota: vai para `cancelamento_recusado`. Logo depois do pedido o status
  é `cancelling`.
- O webhook tenta cinco vezes (até 2 h depois) e não garante a ordem.

## Armadilhas do Portal Nacional (leiaute 1.02)

A Sefin valida pelo XSD e por regras do Anexo I (cópias em
`resources/nacional/xsd`); a recusa vem síncrona, com código. Tudo abaixo
foi conferido na produção restrita em 09/12/2026 (`nacional:testar`).

- O leiaute é o 1.02 (NT 009): a produção restrita só aceita ele desde
  07/12/2026 (E1235 no atributo `versao`), e na produção ele fica em `/v2`.
  O 1.01 (`/SefinNacional`) tem fim por anunciar.
- A chave de acesso do 1.02 tem letras no código final
  (`…2612` + `00001S880` + `2`). Nada de `\d{50}`: use `[0-9A-Z]{50}`; o
  número segue nas posições 24 a 36 (`ChaveDeAcesso`).
- No software e no desenvolvimento (cIndOp 100501) o IBS incide no endereço
  do tomador, e a DPS sem ele inteiro é recusada (E0239). Com CNPJ, o
  município precisa ser o do cadastro (E0244). Os SaaS não mandam o IBGE:
  `EnderecoDoTomador` completa pela Receita na criação, e a nota que ficar
  sem endereço vai pela Notaas. A nutrição (030101) incide no prestador e
  dispensa.
- Mesmo na produção restrita o tomador precisa existir na Receita (E0207,
  regras 258 e 264) e não pode ser o prestador (260). O `nacional:testar` usa
  o CNPJ público do Banco do Brasil, com endereço em Brasília.
- A API de DANFSe do ADN está suspensa desde a NT 008 v1.02 (03/08/2026):
  quem emite gera o próprio. O nosso sai do XML da nota
  (`Nacional/Danfse`), igual ao pixel ao da Notaas (Typst, Liberation Sans
  2.1; medidas e procedência em `resources/danfse/README.md`). Sem o XML
  não há PDF: os dois vêm na reconciliação ou no "Buscar PDF". A nota
  cancelada ganha o PDF de novo, no mesmo link, com a marca d'água.
- O XML do nacional só traz o código do município do tomador: o nome no
  DANFSe vem da nota (`tomador_cidade`), como a Notaas faz com o que recebe.

- Sem `pAliq` para ME/EPP do Simples com ISS não retido (E0625). Os 2,01%
  do perfil são para a Notaas, que calcula do lado dela.
- A assinatura vai sem prefixo (E1228), como última filha da DPS, em C14N
  inclusivo com RSA-SHA256. A Sefin guarda a DPS reserializada: o digest de
  uma nota baixada do portal não confere, e isso não é defeito nosso.
- `dhEmi` sai um minuto antes, no fuso de São Paulo (E0008), e `dCompet`
  nunca passa da emissão (E0015).
- O id da DPS é `DPS` + município + `2` + CNPJ + série(5) + número(15). Série
  00001 a 49999 é de aplicativo próprio (a Notaas usa 01608, o emissor web
  70000); a nossa é a da empresa (`serie_dps`). O número sai de
  `Sequencia`, um por empresa, ambiente e série: o da HelpFlux ficou com o
  nome de antes do multiempresa (`dps:<ambiente>:<série>`), e o das outras
  leva o id (`dps:<empresa>:<ambiente>:<série>`). Renomear o da HelpFlux
  deixaria o código antigo, no meio de um deploy, recomeçar do 1.
- A mesma DPS duas vezes dá E0014: a nota já existe, e `GET /dps/{id}` traz a
  chave. O reenvio pergunta antes de mandar o mesmo XML de novo. Nesse
  caminho o id vai só com os 42 números, sem o "DPS" (E2400); a DPS que não
  gerou nota dá 404 com E2404. Os testes simulavam a Sefin e não pegaram:
  achado na primeira nota real, em 10/12/2026.
- A DPS sai sempre com `tpRetISSQN` 1 (não retido), e para tomador com CNPJ
  isso dá E0657. A parametrização de Santa Maria de Jetibá, vigente desde
  01/08/2026, pede retenção (pelo tomador ou pelo intermediário, tipos 2 e
  3) nos 333 serviços do município, sem poupar prestador ME/EPP nem tomador
  de outro município; só não vale para CPF. Ela se lê com o certificado em
  `GET https://adn.nfse.gov.br/parametrizacao/3204559/{aaaa-mm-dd}/retencoes`.
  As notas para CNPJ no 1.01 (as da Notaas até 09/12/2026) passaram sem
  retenção; a primeira no 1.02, do TreinaEdu em 10/12/2026, foi recusada. O
  contador orientou "não retido" (10/12/2026). Por isso, desde 10/12/2026
  há a reserva: no E0657 do 1.02 a mesma nota vai de novo no 1.01, com outra
  DPS, pelo endereço `sefin_101` (`/SefinNacional`, só na produção) e fica
  com `leiaute = 1.01`. `NACIONAL_RESERVA_E0657=false` desliga. Em
  10/12/2026 funcionou: a nota da SAID-CARE (TreinaEdu), emitida de novo,
  virou a NFS-e nº 79 pela DPS nº 4, com o XML igual ao da nº 56 da Notaas
  fora número, datas, série e endereço em maiúsculas. Não sabemos até quando
  o 1.01 aceita: se ele também recusar, a nota fecha como erro, sem laço.
  A chave de acesso do 1.01 sai só com números. O definitivo é a prefeitura corrigir a regra ou cadastrar
  exceções ([multiempresa, fase 0](docs/superpowers/specs/2026-12-10-multiempresa.md)).
- O cancelamento é o evento 101101, com motivo de 15 a 255 caracteres. O
  pedido sem resposta que não virou evento não chegou: a reconciliação
  libera o botão Cancelar de novo.

## Mapa

| onde | o quê |
|---|---|
| `app/Models/` | `Nota`, `User`, `Aplicacao`, `CertificadoA1`, `Perfil` (todos com `Concerns/PertenceAEmpresa`) e `Empresa` (o emitente; a HelpFlux é a `PRINCIPAL`) |
| `app/Support/EmpresaAtual.php` | a empresa de quem usa o sistema agora (sessão, API ou comando); `dentroDe` para a plataforma agir noutra |
| `app/Services/DoisFatores.php`, `app/Support/LoginPendente.php` | o segundo fator: segredo, QR code, conferência do código e de recuperação, a marca da sessão; o login entre a senha e o código |
| `app/Services/` | `EmitirNota` (tela e API), `EmitirDeNovo` (a nota de SaaS recusada), `FecharNota`, `CancelarNota`, `VerificarNota`, `AvisarAplicacao`, `ResumoDasNotas` (as contas do painel), `ClientesDasNotas` (os clientes já atendidos) |
| `app/Services/Emissor/` | contrato `Emissor`, `Emissores` (o gateway de cada nota), `NotaasEmissor`, `NacionalEmissor`, `EmissorFalso`, `PayloadDaNota` |
| `app/Services/Emissor/Nacional/` | `DpsNacional`, `PedidoDeCancelamento`, `AssinaturaXml`, `Certificado`, `SefinNacional`, `DocumentosDaNota`, `EnderecoDoTomador`; o A1 pela tela: `TrocarCertificado`, `ConferenciaNaSefin`, `SituacaoDoCertificado` (faixa e e-mail), `PfxLegado` (RC2 pela linha de comando); `ParametrizacaoMunicipal` (convênio e serviços do município no ADN, para o cadastro da plataforma) |
| `app/Services/Emissor/Nacional/Danfse/` | o DANFSe do XML: `Danfse::gerar`, `DadosDoDanfse` (campos e regras do parser da Notaas), `DesenhoDoDanfse` (leiaute), `TextoDoDanfse` (métricas do Typst), `PdfDoDanfse` (tFPDF); recursos em `resources/danfse` |
| `app/Services/ConsultaCadastral.php` | CNPJ na Receita e CEP no ViaCEP (a tela e o endereço do tomador) |
| `app/Support/MesDaDescricao.php` | o mês escrito na descrição, na nota copiada |
| `app/Support/MarcasDasOrigens.php` | ícone e cores de cada SaaS (a lista e o painel) |
| `app/Http/Controllers/` | `NotaController` (tela), `PainelController` (mês pedido, escala do eixo e a cor de cada serviço), `Api/NotaApiController`, `NotaasWebhookController`, `ConsultaController` (CEP e CNPJ), `ClienteController` (a busca dos já atendidos), `DocumentoController` (XML e DANFSe do nacional, link assinado), `CertificadoController` (a aba, só admin com a senha confirmada), `UsuarioController` (a aba Usuários, idem; também zera o 2FA), `Auth/DoisFatoresController` (a segunda etapa do login), `DoisFatoresDoPerfilController` (códigos de recuperação e troca de aparelho); `Plataforma/` (a aba Empresas, só da plataforma com a senha confirmada: `EmpresaController`, `PerfilController`, `MasterDaEmpresaController`) |
| `app/Console/Commands/` | `usuario:criar`, `usuario:plataforma`, `usuario:zerar-dois-fatores`, `aplicacoes:criar`, `aplicacoes:revogar`, `notas:reconciliar`, `nacional:certificado`, `nacional:testar`, `nacional:avisar-certificado` |
| `routes/console.php` | reconciliação a cada 5 min, `queue:work` a cada minuto (a VPS não tem supervisor) e o aviso do certificado às 8h |
| `resources/views/notas/` | formulário (Alpine: máscaras, busca de CNPJ e CEP) e lista |
| `resources/views/painel/`, `components/valor.blade.php` | o painel; o `<x-valor>` é o valor em reais que o olhinho esconde: valor novo na tela passa por ele |
| `deploy/`, `.github/workflows/deploy.yml` | provisionamento, nginx e deploy por SSH |

## Comandos

O ambiente local roda em Docker, com MySQL também nos testes (porta 3311 no
host): o índice único com nulo, base da idempotência, se comporta diferente
no SQLite.

```bash
docker compose up -d mysql app
docker compose exec -T app php artisan test                 # PHPUnit
# Sem Docker: MySQL do Mac (banco notas_testing, usuário notas/secret)
DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=notas DB_PASSWORD=secret php artisan test
docker compose exec -T app php artisan test --filter=Nome   # um arquivo ou caso
docker compose exec -T app ./vendor/bin/pint --dirty        # estilo
npm run build && npx playwright test                        # E2E (no host, banco notas_e2e)
```

No E2E, as consultas de CEP e CNPJ são simuladas com `page.route`. Os testes
dividem o banco, então um teste que emite nota muda a lista que os seguintes
encontram.

## Como trabalhar aqui

- Ajuste pequeno ou médio vai direto: branch, testes da área, suíte inteira e
  E2E antes do PR. O merge é do João, ou do Claude quando ele autorizar. O
  deploy é manual desde 08/12/2026 (Actions sem créditos): depois do merge,
  `bash deploy/deploy-manual.sh` na `main` atualizada (suíte, script do
  servidor e conferência). Coluna nova que o código passa a ler vai num
  deploy antes dele: entre o `git reset` e o `migrate` o código novo roda
  sobre o banco antigo (foi assim na fase 2 do multiempresa, PR #37).
- Produção (`/var/www/notas`, `php8.4`, usuário `deploy`) não é lida daqui.
  Quando precisar de um dado, passe ao João um comando que só lê e não
  imprime segredo nem dado do cliente.
- **Validar uma nota** é comparar o DANFSe com o de uma nota emitida no portal
  para o mesmo serviço (`pdftotext -layout`), campo a campo. Diferença só de
  aparência não é defeito:
  - a série da DPS (01608 é a da Notaas, 70000 a do emissor web);
  - NBS sem pontos, telefone sem máscara e município em maiúsculas;
  - "BR" no país;
  - a linha da Lei 12.741.
- Comentários em português explicam o porquê, com a data e o caso real que
  motivou a regra; siga a densidade do código em volta. Commits em português
  no formato `tipo(escopo): frase`. Textos visíveis sem travessão.
