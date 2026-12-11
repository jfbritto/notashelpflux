# Multiempresa: o emissor para outras empresas

> 10/12/2026. Desenho. Revisto no mesmo dia, depois da reserva do E0657
> (PR #33): seções 2, 3.6, 5, 6 e 7. A fase 1 foi feita também em
> 10/12/2026, e a fase 2 entre 10 e 11/12/2026 (seção 5); as outras não
> começaram.
> Complementa a
> [spec principal](2026-08-11-notas-helpflux-design.md) e a do
> [Portal Nacional](2026-12-09-emissao-direta-portal-nacional.md): o que elas
> dizem sobre a nota, os gateways e a API continua valendo para cada empresa.
> As decisões marcadas como **em aberto** são do João.

## 1. Por quê

Em 10/12/2026 o João decidiu preparar o emissor para vender. Hoje ele tem
um emitente só, a HELPFLUX SOLUCOES EM TECNOLOGIA LTDA: o CNPJ, os códigos
fiscais e o certificado estão amarrados a ela. Vender significa que cada
cliente emite as notas do próprio CNPJ, pela tela e pela API, com os próprios
usuários, sem enxergar nada dos outros.

O objetivo da primeira versão é estreito de propósito: **prestadores de
serviço do Simples Nacional (ME/EPP), em municípios conveniados ao Ambiente
Nacional, emitindo pelo Portal Nacional**. É exatamente o caso que a HelpFlux
já valida em produção. Cada passo além disso (MEI, lucro presumido, outro
gateway) traz regras novas da DPS e fica para depois (seção 8).

## 2. O que hoje é de um CNPJ só

| onde | o que guarda | no multiempresa |
|---|---|---|
| `config/fiscal.php`, `prestador` | CNPJ, município, situação no Simples | colunas da empresa |
| `config/fiscal.php`, `perfis` | códigos do serviço, NBS, tupla IBS/CBS, alíquota, se exige o endereço do tomador | perfis da empresa, no banco |
| `config/fiscal.php`, `origens` | a tela e os SaaS da HelpFlux | a tela e as aplicações de cada empresa |
| `certificados_a1` | um certificado ativo | um ativo por empresa |
| `sequencias` (`dps:<ambiente>:<série>`) | o número da DPS | um contador por empresa |
| `aplicacoes` | as chaves da API | cada aplicação pertence a uma empresa |
| `users` (`papel`) | master e emissor | usuário de uma empresa, mais o papel da plataforma |
| `config/fiscal.php`, `notaas` | uma conta da Notaas | só da HelpFlux (decisão 3) |

O `prestador` é lido em 9 arquivos de `app/` (o `DpsNacional`, o
`PedidoDeCancelamento`, a troca do certificado, os controllers da tela e da
API, entre outros), e os `perfis` em 8 arquivos de `app/` e na view do
painel. Todos
passam a ler da empresa da nota ou do usuário.

O que já funciona por nota e não muda: o gateway e o leiaute gravados
(`notas.emissor` e `notas.leiaute`), o `FecharNota` e seus destinos, a
idempotência do reenvio, os documentos em `storage/app/private/nfse/{id}`
servidos por link assinado e o DANFSe gerado do XML (os dados do emitente
saem do próprio XML). O "Emitir de novo" (`EmitirDeNovo`) copia os dados do
pedido da nota recusada; no multiempresa, a lista do que ele copia ganha o
`empresa_id`.

## 3. Decisões

1. **A empresa é o emitente: um CNPJ, uma empresa.** Filial com outro CNPJ é
   outra empresa. A HelpFlux vira a empresa nº 1 (seção 4).
2. **Um banco só, com `empresa_id`.** Entra em `notas`, `users`,
   `aplicacoes`, `certificados_a1` e na tabela nova de perfis; o nome da
   sequência ganha a empresa (`dps:<empresa>:<ambiente>:<série>`). Banco por
   cliente daria isolamento mais forte, mas multiplica migração, backup e
   deploy numa VPS que já divide espaço com os outros apps, com deploy manual.
   O risco do banco único é uma consulta esquecida mostrar a nota de outra
   empresa; a resposta está na decisão 9.
3. **Cliente emite só pelo Portal Nacional.** A conta da Notaas é da
   HelpFlux, e o prestador fica configurado do lado dela, não vai no corpo
   (E0120). Usar a Notaas para clientes exigiria cadastrar cada um lá e
   pagar o plano dela; pela Sefin não há custo por nota. A HelpFlux mantém a Notaas como reserva enquanto quiser.
   Pré-requisito do cliente: o município dele aderiu ao Ambiente Nacional.
   Isso se confere na hora do cadastro em
   `GET https://adn.nfse.gov.br/parametrizacao/{município}/convenio` (com o
   certificado; responde `aderenteAmbienteNacional` e
   `aderenteEmissorNacional`, conferido em 10/12/2026 para 3204559). Desde
   11/12/2026 o cadastro da plataforma confere e exige as duas adesões
   (`ParametrizacaoMunicipal`); município sem convênio responde 404.
4. **Perfis por empresa, no banco, cadastrados pela HelpFlux a partir de uma
   nota real do cliente.** A regra de hoje continua, com outro endereço: o
   código fiscal nunca sai do formulário de emissão nem do corpo da API, sai
   do perfil; e a tupla IBS/CBS de um perfil só entra copiada de uma nota
   real emitida no portal para o mesmo serviço e o mesmo prestador. O
   cadastro do perfil é uma tela da plataforma, não do cliente, e confere o
   `cTribNac` contra os serviços do município
   (`GET /parametrizacao/{município}/{competência}/servicos`, que em
   10/12/2026 trouxe 333 serviços para Santa Maria de Jetibá). Os perfis
   foram para o banco em 10/12/2026 (PRs #39 e #40), e a regra do CLAUDE.md
   passou a dizer "do perfil da empresa". A tela e a conferência do
   `cTribNac` vieram em 11/12/2026, com a tupla IBS/CBS inteira ou nada e
   a procedência obrigatória.
5. **Regime tributário: só Simples Nacional ME/EPP na primeira versão.** A
   DPS de hoje foi montada e validada para ele (`opSimpNac` 3, sem `pAliq`
   com ISS não retido, E0625). MEI e os regimes normais mudam campos e
   regras, e cada um precisa de nota real antes de entrar.
6. **Retenção do ISS pela parametrização do município.** O `tpRetISSQN`
   hoje é fixo em "não retido". Cada município cadastra no sistema nacional
   quem deve reter (`GET /parametrizacao/{município}/{competência}/retencoes`,
   com serviços, tipos de retenção e exceções por tipo de tomador), e no
   leiaute 1.02 a Sefin recusa a DPS que discorda dela (E0657); o 1.01
   aceitava, e o Emissor Web só mostrava um alerta. O 1.02 não tem campo
   para justificar a discordância. O caso da
   HelpFlux (fase 0) mostrou que a parametrização pode discordar da leitura
   do contador, e aí só a prefeitura resolve, corrigindo a regra ou
   cadastrando exceção. A reserva no 1.01 (10/12/2026) é remédio temporário (o
   1.01 vai sair, sem data anunciada) e não entra como solução para cliente.
   No multiempresa:
   - no cadastro da empresa, ler a parametrização de retenção do município
     e mostrar ao cliente, para o contador dele confirmar antes da primeira
     nota;
   - antes de montar a DPS, decidir a retenção pela parametrização do
     município de incidência (com cache por competência) e pelo tomador;
   - quando o contador do cliente discordar da parametrização, a empresa só
     emite para esses tomadores depois que a prefeitura corrigir.

   Como a retenção tem efeito fiscal e no valor que o prestador recebe, o
   comportamento é confirmado com o contador antes de ir para o código.
7. **Papéis.** Dentro da empresa, os dois de hoje: master (tudo da empresa,
   inclusive certificado e usuários) e emissor (só as notas que emitiu). Acima
   delas, o papel da plataforma, da equipe da HelpFlux: cadastra empresas e
   perfis e dá suporte. Se a plataforma vê as notas do cliente estava em
   aberto; a proposta era que não visse por padrão, com um "entrar como"
   que o master do cliente autoriza e que fica registrado. Em 11/12/2026 a
   primeira versão seguiu a proposta: a plataforma não vê as notas
   (`users.plataforma`, a aba Empresas). O "entrar como" não existe ainda.
8. **Certificado por empresa, enviado pelo master do cliente** pela aba
   Certificado que já existe. O `TrocarCertificado` já confere o CNPJ do
   certificado; passa a conferir contra o CNPJ da empresa. Ficam cifrados
   como hoje. Todos os certificados dependerem de uma chave só é um risco que
   cresce com o número de clientes; a proposta é uma chave própria para
   eles, separada do `APP_KEY`, com um comando de rotação.
9. **O isolamento não depende de lembrar.** Os modelos com `empresa_id`
   ganham um escopo global que filtra pela empresa do usuário ou da
   aplicação autenticada; o `Nota::visivelPara` e o Gate `gerir-nota`
   continuam por cima, para o emissor. Um teste percorre todas as rotas da
   tela e da API com duas empresas e confere que nenhuma resposta traz dado
   da outra. O comando e o job que rodam sem usuário (reconciliação, avisos)
   dizem a empresa de forma explícita.
10. **Série da DPS por empresa, perguntada no cadastro.** O id da DPS já
    leva o CNPJ, então empresas diferentes não colidem. O cuidado é o
    cliente que já emite por outro sistema na mesma série: a mesma DPS duas
    vezes dá E0014. O cadastro pergunta qual série ele usa e escolhe outra
    da faixa de aplicativo próprio (00001 a 49999).
11. **A API dos clientes é a mesma.** O contrato da spec principal não muda;
    a aplicação autenticada diz a empresa, e a unicidade passa a ser
    `(empresa_id, origem, referencia_externa)`.
12. **Cadastro assistido na primeira versão.** A HelpFlux cadastra a
    empresa, confere o convênio do município, monta os perfis a partir de
    notas reais do cliente e acompanha as primeiras emissões. O
    autoatendimento esbarra na decisão 4: perfil sem nota real é palpite
    fiscal.

## 4. A HelpFlux como empresa nº 1

A migração não pode mudar nenhuma nota da HelpFlux.

- A empresa nº 1 nasce com os valores de hoje do `config/fiscal.php`, e os
  três perfis vão para o banco com os mesmos valores.
- **Teste de regressão:** para um conjunto fixo de notas, a DPS montada antes
  e depois da migração sai igual, byte a byte, antes da assinatura. O mesmo
  vale para o payload da Notaas.
- **A sequência continua de onde parou.** Um número repetido daria E0014,
  e o reenvio poderia tomar a nota antiga pela nova. Por isso o contador da
  HelpFlux ficou com o nome de antes, `dps:<ambiente>:<série>` (fase 2):
  renomeá-lo deixaria o código antigo, no meio de um deploy, recomeçar do
  1. Só as outras empresas levam o id no nome.
- João, Brunelli, as aplicações dos SaaS e o certificado ficam na empresa 1.
  As origens da HelpFlux (TreinaEdu, Hotel em Dia e as outras) são
  aplicações dela.
- A Notaas continua só para a empresa 1.

## 5. Fases

0. **Retenção do ISS da HelpFlux.** Em 10/12/2026 a Sefin recusou uma nota
   do TreinaEdu para uma empresa (E0657). A parametrização de Santa Maria de
   Jetibá, vigente desde 01/08/2026, exige retenção pelo tomador ou pelo
   intermediário nos 333 serviços do município quando o tomador tem CNPJ,
   inclusive com prestador do Simples, e não tem exceção cadastrada. O
   contador orientou "não retido". Feito no mesmo dia:
   - **Reserva no 1.01 (PR #33):** a nota recusada com E0657 no 1.02 vai de
     novo no 1.01, com outra DPS. A nota da SAID-CARE, emitida de novo pelo
     botão novo, saiu como NFS-e nº 79, e o TreinaEdu recebeu o retorno.
   - **"Emitir de novo"** para a nota de SaaS recusada.

   Falta a prefeitura corrigir a regra ou cadastrar exceção, pedido que vai
   pelo contador. Até lá, as notas da HelpFlux para CNPJ dependem do 1.01.
1. **A empresa como entidade (feita em 10/12/2026).**
   - Tabela `empresas` (CNPJ, razão social, município e situação no
     Simples), com a HelpFlux como nº 1, criada dos valores do
     `config/fiscal.php`. O emitente da DPS e do pedido de cancelamento é
     `$nota->empresa`; o `prestador` do config só serve à migração e aos
     comandos que rodam sem banco.
   - `empresa_id` obrigatório em `notas`, `users`, `aplicacoes` e
     `certificados_a1`, com as linhas de antes na HelpFlux. A idempotência
     da API é `(empresa_id, origem, referencia_externa)`.
   - Isolamento (decisão 9): `PertenceAEmpresa` e `EmpresaAtual`. O teste
     de isolamento percorre todas as rotas com login, com duas empresas, e
     falha quando o escopo é desligado.
   - Regressão: a DPS e o pedido de cancelamento da HelpFlux, antes da
     assinatura, saem iguais aos gabaritos gravados antes da troca
     (`tests/Fixtures/dps`, `EmpresaNaDpsTest`).
   - Ficaram para a fase 2, marcados no código: o certificado, que segue um
     só, o da HelpFlux (`EmpresaAtual::ouPrincipal`, `Empresa::principal`);
     os perfis, que seguem no config; e a sequência da DPS, que segue
     `dps:<ambiente>:<série>`.
2. **Perfis, certificado e sequência por empresa.** Em três PRs, cada um
   com o seu deploy:
   - **Certificado, série e contador (feito em 10/12/2026, PRs #37 e
     #38).** As colunas `nome` e `serie_dps` foram num deploy antes do
     código que as lê. Cada empresa assina e conecta com o próprio A1 (o do
     `.env` é só da HelpFlux), usa a própria série e o próprio contador, e
     tem a própria aba, faixa e e-mail do certificado. Sem nota, a empresa
     sai do CNPJ da chave de acesso. A Notaas ficou só para a HelpFlux,
     como diz a seção 4. Os comandos `nacional:certificado`,
     `nacional:testar` e `nacional:avisar-certificado` têm `--empresa`.
     Saiu o `EmpresaAtual::ouPrincipal`.
   - **Perfis no banco (feito em 10/12/2026, PRs #39 e #40).** Antes,
     gabaritos do corpo da Notaas (`tests/Fixtures/notaas`), ao lado dos da
     DPS. A tabela `perfis` foi num deploy antes do código, com os três da
     HelpFlux copiados do config (conferidos campo a campo) e a
     procedência de cada um. Depois o código passou a ler da tabela, e o
     config perdeu os perfis; os gabaritos saíram iguais. A chave do perfil
     vale dentro da empresa, na nota, na tela, na API e nos comandos. O
     `nacional:testar` passou a precisar do banco.
   - **Papel da plataforma e telas (feito em 11/12/2026, PRs #41 e
     #42).** A coluna
     `users.plataforma` foi num deploy antes do código. Quem é da
     plataforma (só master da HelpFlux, ligado pelo `usuario:plataforma`)
     tem a aba Empresas: cadastra a empresa, com o convênio do município
     conferido no ADN e a situação no Simples fixa em ME/EPP (decisão 5);
     os perfis, com o `cTribNac` conferido nos serviços do município; e só
     o primeiro master, porque outro, com a empresa já de pé, seria o
     "entrar como" sem o cliente saber.
     Depois da primeira nota, CNPJ, município e série não mudam pela tela.
     A empresa sem perfil vê um aviso na tela de emissão. Ainda não
     entraram a leitura da retenção do município (decisão 6, que espera o
     contador), a chave própria dos certificados (decisão 8) e uma tela
     para as aplicações da API, que seguem pelo `aplicacoes:criar`.
3. **Piloto.** Uma segunda empresa real, primeiro na produção restrita
   (`nacional:testar` com o certificado dela), depois na produção, com as
   primeiras notas conferidas contra notas do portal, como fazemos com as da
   HelpFlux.
4. **Venda.** Cobrança pela conta Stripe da HelpFlux (com metadata `app`
   própria; ler `~/Projetos/stripe-helpflux/README.md` antes), termos de
   uso, contrato de tratamento de dados e a página de venda.

## 6. Riscos

- **Vazamento entre empresas.** É o risco que derruba o produto. Resposta:
  decisão 9, e revisão de segurança antes do piloto.
- **Nota errada de cliente.** O erro fiscal é do cliente, mas o nome é o
  nosso. Resposta: perfil só de nota real, primeiras notas conferidas e
  termos claros sobre responsabilidade.
- **Município novo, regra nova.** Cada município tem alíquotas, retenções e
  regimes especiais próprios, e o E0657 mostrou que a parametrização pode
  mudar o resultado de uma nota que antes passava. Resposta: ler a
  parametrização antes de emitir (decisão 6) e tratar município novo como
  etapa de homologação no cadastro.
- **O fim do 1.01.** Quando a Sefin desligar o leiaute 1.01, a reserva do
  E0657 para de funcionar, e as notas da HelpFlux para CNPJ voltam a ser
  recusadas se a prefeitura ainda não tiver corrigido a regra. Resposta:
  cobrar a prefeitura (fase 0) e conferir a lista de "Não emitidas" depois
  de cada lote.
- **Certificados de terceiros guardados aqui.** Resposta: decisão 8, e
  nunca em log, no git ou no chat, como já é a regra.
- **Dados pessoais dos clientes dos clientes.** O sistema passa a tratar
  CPF, endereço e e-mail de tomadores em nome de outras empresas. Isso pede
  contrato e termos revisados por quem entende de LGPD antes da venda.
- **Uma VPS para tudo.** O emissor divide o servidor com os outros apps da
  HelpFlux e roda a fila pelo agendador. Para os primeiros clientes basta; a
  partir de algum volume, separar o servidor.

## 7. Em aberto

1. **Retenção do ISS:** a resposta da prefeitura de Santa Maria de Jetibá
   ao pedido do contador (fase 0). Não bloqueia as notas da HelpFlux
   enquanto o 1.01 aceitar.
2. **Para quem vender primeiro:** que tipo de prestador. Isso define o
   catálogo de perfis e o piloto.
3. ~~**A plataforma vê as notas do cliente?**~~ Não, na primeira versão
   (decisão 7, 11/12/2026). Fica em aberto o "entrar como".
4. **Preço e plano:** por nota, por faixa ou mensalidade fixa.
5. **Marca e endereço:** continua em notas.helpflux.com.br ou ganha nome
   próprio.

## 8. Fora do escopo da primeira versão

- MEI e lucro presumido ou real.
- Outros gateways para clientes (Notaas ou emissores municipais) e
  municípios fora do Ambiente Nacional.
- Um usuário em várias empresas, como um escritório de contabilidade com
  vários clientes. É um pedido provável e fica desenhado para depois: hoje o
  usuário pertence a uma empresa só.
- NF-e de produto.
