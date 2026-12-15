# notas.helpflux.com.br

Plataforma de emissão de NFS-e da HelpFlux. Um emitente só, várias origens:

| origem | como emite |
|---|---|
| TreinaEdu | pela API, a cada cobrança paga (desde 13/10/2026) |
| Hotel em Dia | pela API, a cada cobrança paga (ligado em 13/10/2026) |
| HelpDiet | pela API (depois; hoje não emite por aqui) |
| Nutrição e desenvolvimento | pela interface, avulsa |

Todas saem do mesmo CNPJ, o da HELPFLUX SOLUCOES EM TECNOLOGIA LTDA. Não são
vários emitentes: são origens do mesmo emitente. A plataforma existe para não
escrever o módulo de nota fiscal uma terceira vez e para tirar a emissão manual
do portal nacional.

Há dois caminhos até a prefeitura, gravados em cada nota (`notas.emissor`). As
notas da API vão pelo de `FISCAL_EMISSOR`; na emissão manual, o admin escolhe
entre os dois quando o certificado A1 está configurado (a emissora segue o
padrão). A lista mostra o emissor de cada nota ao admin.

- **Notaas** (`notaas`): ela assina e fala com o Portal Nacional. O plano
  grátis dá 20 notas por mês.
- **Portal Nacional direto** (`nacional`, desde 12/2026): a plataforma assina
  a DPS com o certificado A1 da HelpFlux e fala com a Sefin Nacional, sem
  intermediário. O XML e o DANFSe ficam guardados aqui e saem por link
  assinado. O DANFSe é gerado aqui, do XML, igual ao da Notaas (a API do
  ADN que o servia está suspensa desde a NT 008). Desenho em
  [docs/superpowers/specs/2026-12-09-emissao-direta-portal-nacional.md](docs/superpowers/specs/2026-12-09-emissao-direta-portal-nacional.md).

Uma nota nunca troca de caminho depois de criada: a que nasceu na Notaas é
consultada e cancelada pela Notaas, mesmo com o padrão já no nacional.

No Portal Nacional, a DPS sai no leiaute 1.02. Se a Sefin recusar com E0657
(a regra de retenção do ISS de Santa Maria de Jetibá, que no 1.01 só
alertava), a mesma nota vai de novo no 1.01, com outra DPS
(`NACIONAL_RESERVA_E0657`, ligado por padrão). A nota de um sistema que a
prefeitura recusou ganha, pelas mãos do master, o botão **Emitir de novo**:
nasce outra nota com os mesmos dados e a referência do sistema, que recebe o
aviso como de costume.

Dois papéis (aba **Usuários**, do master, desde 10/12/2026): o **master** vê
todas as notas, o certificado e os usuários; o **emissor** emite e vê só as
notas que ele mesmo emitiu. Usuário não se apaga, se desativa, e o
desativado sai na hora.

## Estado

No ar em notas.helpflux.com.br desde agosto/2026.

- **Multiempresa, fase 1** (10/12/2026): o emitente é a empresa da nota
  (tabela `empresas`; a HelpFlux é a nº 1), e cada empresa só alcança as
  próprias notas, usuários, aplicações e certificados
  ([desenho](docs/superpowers/specs/2026-12-10-multiempresa.md)). Na fase
  2 (10 e 11/12/2026), o certificado A1, a série e o contador da DPS passaram a
  ser de cada empresa, a Notaas ficou só para a HelpFlux, e os perfis de
  serviço saíram do `config/fiscal.php` para o banco (tabela `perfis`, um
  conjunto por empresa), com os da HelpFlux iguais. Desde 11/12/2026 a
  aba **Empresas**, de quem é da plataforma (`php artisan
  usuario:plataforma email`), cadastra a empresa cliente (com o convênio do
  município conferido no ADN), os perfis dela (com o cTribNac conferido nos
  serviços do município) e o primeiro master. A plataforma não vê as notas
  dos clientes. Ainda não há empresa cliente: o próximo passo é o piloto.

- **Verificação em duas etapas** (11/12/2026), obrigatória para todos:
  depois da senha, o código do aplicativo autenticador (ou um dos oito
  códigos de recuperação). Quem ainda não ligou liga no primeiro login. O
  perfil mostra os últimos acessos e avisa do código errado depois da senha
  certa; o master zera o de quem perdeu o celular (aba Usuários), e o
  `php artisan usuario:zerar-dois-fatores email` zera qualquer um. Senha de
  12 caracteres ou mais, fora das vazadas em produção, e HSTS.

- **Emissão pela tela** (nutrição e desenvolvimento), lista com filtros
  (situação, serviço e origem; abre nas emitidas e em emissão), cancelamento
  com motivo e "Verificar agora". "Copiar" (15/12/2026, antes "Repetir") abre
  uma nota nova com os dados de outra, com o mês da descrição atualizado, e
  avisa se o cliente já tem nota do serviço no mês. "Cliente já atendido"
  acha o cliente nas notas manuais emitidas, sem cadastro. O CNPJ colado
  preenche o cliente pela Receita (BrasilAPI, com o minhareceita.org de
  reserva), e o CEP completa a cidade e o código IBGE.
- **Painel** (`/painel`, a tela inicial desde 10/12/2026): o emitido no mês
  com a variação sobre o anterior, notas, canceladas, os 12 meses empilhados
  por serviço (com balão e tabela), por serviço, por origem (só o master) e
  os maiores clientes; no alto, o que pede atenção. Conta só as emitidas,
  pelo mês da emissão em Brasília, no recorte de quem olha. O olhinho do
  topo esconde os valores em todas as telas, o contador da Notaas também.
- **Fechamento da nota** pelo webhook da Notaas (`/webhooks/notaas`, de pé
  desde o PR #6) e pela reconciliação (`notas:reconciliar`, a cada 5 min).
- **API para os SaaS** (`POST /api/notas`, `GET /api/notas/{referencia}`,
  `GET /api/notas`), autenticada por `x-api-key`, com idempotência por
  (origem, referência). Origem e perfil vêm do cadastro da aplicação, nunca
  do corpo. Aplicações são criadas e revogadas por comando:

  ```bash
  php artisan aplicacoes:criar "Hotel em Dia" hotelemdia software https://<saas>/webhooks/notas
  php artisan aplicacoes:revogar <id>
  ```

  A chave e o segredo do retorno aparecem uma vez só, na criação.
- **Retorno assinado** aos SaaS: `POST` na `callback_url` com
  `X-Notas-Event` (`nota.emitida`, `nota.erro`, `nota.cancelada`,
  `nota.documentos`) e `X-Notas-Signature: sha256=<HMAC-SHA256 do corpo>`.
  Três tentativas com espera crescente **só com fila de verdade**
  (`QUEUE_CONNECTION=database`; o agendador roda o `queue:work`). Com
  `sync`, o envio é uma tentativa só, na hora.
- **Portal Nacional direto**: DPS no leiaute 1.02 (NT 009) validada contra o XSD
  oficial nos testes, assinatura XMLDSig conferida por uma implementação
  independente, reenvio que pergunta pela DPS antes de mandar de novo, e
  cancelamento por evento 101101. Dois comandos de implantação:

  ```bash
  php artisan nacional:certificado            # titular, CNPJ e validade, sem segredo
  php artisan nacional:testar --so-validar    # monta, assina e valida, sem enviar
  php artisan nacional:testar                 # emite e cancela na produção restrita
  ```

  O certificado se troca pela **aba Certificado** (admin): o .pfx e a senha
  são conferidos (CNPJ, validade, formato antigo convertido, conexão com a
  Sefin) antes de entrar e ficam cifrados no banco. A partir de 30 dias do
  vencimento o admin vê uma faixa em todas as telas e recebe e-mail
  (`nacional:avisar-certificado`, às 8h; depende do `MAIL_*`).
- **IBS/CBS** nos três perfis (`valores.ibscbs`), cada um com os valores de
  uma NFS-e real do Emissor Nacional para o mesmo serviço. A nutrição tem
  tupla própria (alíquota reduzida, IBS incidindo em Santa Maria de Jetibá).

Feito em 13/10/2026: a virada do TreinaEdu (spec §6 e §10) e o Hotel em Dia
ligado. Falta conferir a primeira nota real do TreinaEdu de ponta a ponta,
apagar o endpoint antigo do TreinaEdu no painel da Notaas e ligar o HelpDiet
([docs/deploy.md](docs/deploy.md), "A virada do TreinaEdu").

O documento de desenho está em
[docs/superpowers/specs/2026-08-11-notas-helpflux-design.md](docs/superpowers/specs/2026-08-11-notas-helpflux-design.md)
e é a fonte da verdade sobre escopo, domínio, contrato da API e a ordem da
virada do TreinaEdu.
