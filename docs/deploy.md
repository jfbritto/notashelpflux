# Subir para produção

`notas.helpflux.com.br` roda na mesma VPS dos outros sistemas, como subdomínio
da HelpFlux. O deploy executa um script por SSH como usuário `deploy`
(`/home/deploy/deploy-notas.sh`, cópia de [deploy/deploy-notas.sh](../deploy/deploy-notas.sh)).

**Desde 08/12/2026 o deploy é manual, do Mac.** O GitHub Actions está sem
créditos, como nos outros projetos, e o workflow só roda à mão. Depois de
cada merge, na `main` atualizada:

```bash
bash deploy/deploy-manual.sh               # suíte, deploy e conferência
bash deploy/deploy-manual.sh --sem-testes  # se a suíte acabou de rodar
```

O script confere que a `main` local é a `origin/main`, roda a suíte no MySQL
do Mac, chama o script do servidor como `deploy` e confere o commit, o `/up`
e os erros do dia no log.

**Webhook da Notaas (desde 13/10/2026).** A conta da Notaas tem dois endpoints
ativos: o antigo do TreinaEdu, que fecha as notas emitidas lá antes da virada,
e `https://notas.helpflux.com.br/webhooks/notaas`. Este só funciona desde o
PR #6: até ali respondia 419 (o CSRF do Laravel 13 não era excluído de
verdade), e quem fechava as notas daqui era a reconciliação. A reconciliação
(`notas:reconciliar`) continua a cada 5 minutos, como rede de segurança.

## Antes de tudo: DNS

Registro **A** para `notas.helpflux.com.br` apontando para `129.121.50.200`,
no mesmo lugar onde o DNS de `helpflux.com.br` é gerenciado. O certbot só
consegue emitir o certificado depois que isso propagar.

## Pré-requisitos na VPS (conferir antes de instalar)

```bash
node -v            # Vite 8 exige Node 20.19+ (ideal: 22). Sem Node, instalar antes.
php8.4 -v          # o site vai no pool 8.4 (o 8.3 é do TreinaEdu)
php8.4 -m | grep -E "pdo_mysql|bcmath|zip"
```

Se não houver Node 20+:

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | bash - && apt-get install -y nodejs
```

## Uma vez, na VPS

Como `root`, criar o banco e o usuário:

```sql
CREATE DATABASE notas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'notas'@'localhost' IDENTIFIED BY '<senha>';
GRANT ALL PRIVILEGES ON notas.* TO 'notas'@'localhost';
FLUSH PRIVILEGES;
```

Clonar (o repositório é público, HTTPS resolve, sem deploy key) e acertar as
permissões **do jeito que o TreinaEdu aprendeu a fazer**: dono `deploy`, grupo
`www-data` no que o php-fpm escreve, com setgid para arquivo novo já nascer no
grupo certo:

```bash
git clone https://github.com/jfbritto/notashelpflux.git /var/www/notas
chown -R deploy:deploy /var/www/notas
chown -R deploy:www-data /var/www/notas/storage /var/www/notas/bootstrap/cache
chmod -R 775 /var/www/notas/storage /var/www/notas/bootstrap/cache
find /var/www/notas/storage /var/www/notas/bootstrap/cache -type d -exec chmod g+s {} \;
```

> Rodar `artisan` como root deixa arquivos de root em `storage/` e o php-fpm
> para de conseguir escrever; foi a causa de um 500 sem rastro no TreinaEdu em
> 12/08/2026. **Tudo daqui em diante roda como `deploy`.**

nginx servindo `/var/www/notas/public` no socket do **PHP 8.4**
(`unix:/var/run/php/php8.4-fpm.sock`; o 8.3 é do TreinaEdu). Depois do DNS
propagar: `certbot --nginx -d notas.helpflux.com.br`.

O `.env` de produção (como `deploy`, a partir do `.env.example`):

```
APP_NAME="Notas HelpFlux"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://notas.helpflux.com.br
APP_LOCALE=pt_BR

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=notas
DB_USERNAME=notas
DB_PASSWORD=<a senha criada acima>

# O retorno aos SaaS (EnviarRetorno) é job com três tentativas. Elas só
# existem com fila de verdade: `database`, esvaziada pelo agendador a cada
# minuto (routes/console.php roda `queue:work --stop-when-empty`; não há
# supervisor). Com `sync` o retorno sai uma vez só, na hora, e a falha fica
# só no log. Trocar para `database` antes de ligar o primeiro SaaS.
QUEUE_CONNECTION=database

FISCAL_EMISSOR=notaas
NOTAAS_API_KEY=<chave da conta Notaas>
# Segredo de assinatura do endpoint /webhooks/notaas, do painel da Notaas.
# Obrigatório: vazio, a rota recusa todo evento com 401 (desde 08/12/2026;
# antes aceitava qualquer POST) e as notas só fecham pela reconciliação.
NOTAAS_WEBHOOK_SECRET=<segredo do webhook no painel da Notaas>
```

Depois do `.env`: `php artisan key:generate && php artisan migrate --force`
(como `deploy`).

O agendador entra no cron **do `deploy`** (não do root, pela mesma razão das
permissões). É ele que roda a reconciliação, que fecha o que o webhook não
fechou, e esvazia a fila do retorno aos SaaS:

```bash
sudo -u deploy bash -c '(crontab -l 2>/dev/null; echo "* * * * * cd /var/www/notas && php artisan schedule:run >> /dev/null 2>&1") | crontab -'
```

## O script de deploy

Em `/home/deploy/deploy-notas.sh`, dono `deploy`, modo 755:

```bash
#!/usr/bin/env bash
set -euo pipefail

cd /var/www/notas

git fetch origin main
git reset --hard origin/main

composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
npm ci && npm run build

php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Permissões: mesmo remédio do TreinaEdu (12/08/2026). O chown não entra
# porque deploy não pode mudar grupo; o setgid das pastas resolve o grupo dos
# arquivos novos, aqui só se garante a escrita.
chmod -R g+w storage bootstrap/cache || echo "AVISO: permissao nao ajustada"
find storage bootstrap/cache -type d -exec chmod g+s {} \; || echo "AVISO: setgid nao aplicado"

echo ">> Deploy das notas completo"
```

Sem reload do php-fpm: o opcache revalida sozinho (mesmo comportamento do
deploy do TreinaEdu) e isso evita dar sudoers ao script. Sem supervisor: quem
esvazia a fila do retorno é o próprio agendador (`routes/console.php`).

## GitHub Actions (parado desde 08/12/2026)

Quando houver créditos, voltar o gatilho do workflow para `push` na `main`.
O resto continua valendo:

O workflow espera os secrets `SSH_HOST`, `SSH_USER`, `SSH_PRIVATE_KEY` e
`SSH_PORT` no repositório `notashelpflux`. Gerar um par NOVO na VPS, dedicado
a isso:

```bash
sudo -u deploy ssh-keygen -t ed25519 -f /home/deploy/.ssh/gh_actions_notas -N ""
sudo -u deploy bash -c 'cat /home/deploy/.ssh/gh_actions_notas.pub >> /home/deploy/.ssh/authorized_keys'
sudo -u deploy cat /home/deploy/.ssh/gh_actions_notas
```

A última linha imprime a chave PRIVADA: colar direto em GitHub → notashelpflux
→ Settings → Secrets and variables → Actions (`SSH_PRIVATE_KEY`), junto de
`SSH_HOST=129.121.50.200`, `SSH_USER=deploy` e `SSH_PORT`. **A chave não passa
por chat nem por e-mail.** Enquanto os secrets não existirem, o job de Deploy
falha e o deploy é manual: `su - deploy -c '/home/deploy/deploy-notas.sh'`.

O sshd desta VPS **não escuta na porta 22 padrão** (o firewall libera a 22,
mas nada está de fato ouvindo nela): confirme com `sudo ss -tlnp | grep ssh`
ou olhando como você mesmo conecta (`ssh ... -p <porta>`) antes de assumir
22. Nesta VPS é `22022`. Porta errada aqui não dá erro óbvio: o job falha com
"connection refused", parecendo problema de rede, quando na verdade é só o
valor do secret (aconteceu de verdade em 14/08/2026, o secret nasceu com 22).

## Depois do primeiro deploy

1. Criar os dois usuários (como `deploy`, em `/var/www/notas`):

```bash
php artisan usuario:criar "João" jf.britto0@gmail.com --papel=admin
php artisan usuario:criar "<nome>" <email> --papel=emissor
```

A senha aparece uma vez só, na saída do comando. No primeiro login a pessoa
liga a verificação em duas etapas (desde 11/12/2026, obrigatória): lê o QR
code com o aplicativo autenticador e guarda os códigos de recuperação.

Quem perdeu o celular e os códigos de recuperação volta a ligar o
aplicativo no próximo login, só com a senha, depois de:

```bash
php artisan usuario:zerar-dois-fatores <email>
```

Na tela, o master faz o mesmo pelos usuários da empresa dele (aba
Usuários, "Zerar 2 etapas"), menos o dele e o de quem é da plataforma.

2. **Emitir uma nota de nutrição de verdade e conferir campo a campo** contra a
   DANFSe de 06/08/2026: código de tributação (04.10.01), item da lista (4.10),
   NBS (1.2301.99.00), local da prestação e município de incidência do ISS. É o
   único jeito de saber que o perfil está certo, porque nota errada só aparece
   depois de emitida. Ela fecha em até 5 minutos, pela reconciliação.

3. ~~Não emitir Desenvolvimento de sistemas antes de conferir o item 1.01 com a
   contabilidade~~ — resolvido em 14/08/2026: nota real emitida para a IJR
   Media Holdings confirmou 010101/1.01, e o config já tem o NBS
   (1.1502.20.00) também confirmado.

4. Conferir o limite do plano da Notaas. O gratuito é de 20 notas por mês
   (corrigido pelo João em 29/11/2026; antes estava 50), e a partir daqui as
   origens somam. O admin vê na lista quantas foram no mês, contra
   `NOTAAS_LIMITE_MENSAL` (padrão 20; mudar no `.env` se o plano mudar, ou 0
   para mostrar só a contagem).

## Portal Nacional direto (sem a Notaas)

Desde 12/2026 a plataforma emite também direto na Sefin Nacional, com o
certificado A1 da HelpFlux (desenho em
`docs/superpowers/specs/2026-12-09-emissao-direta-portal-nacional.md`). O
código vai para produção desligado: enquanto `FISCAL_EMISSOR=notaas`, as notas
da API e as da emissora seguem pela Notaas. Com o certificado configurado, o
admin já pode escolher o portal na emissão manual, nota a nota. A virada é só
no `.env`, nesta ordem, feita pelo João.

Desde 09/12/2026 o certificado entra pela **aba Certificado** (admin, com a
senha do login confirmada): ela confere o arquivo, a senha, o CNPJ, a
validade e a conexão com a Sefin antes de trocar, e guarda o .pfx e a senha
cifrados no banco (tabela `certificados_a1`, com o `APP_KEY`). Quando há um
enviado pela aba, ele vale; o arquivo do passo 1 e as duas primeiras linhas
do passo 2 ficam só como alternativa (sem banco, ou antes da primeira troca
pela aba). Ver "O certificado pela aba", logo abaixo.

1. **O certificado no servidor** (só se não for pela aba), fora do app e do git. O `deploy` lê (a
   reconciliação roda no cron dele) e o php-fpm lê pelo grupo `www-data`.
   Fora de `storage/`, porque o script de deploy faz `chmod -R g+w storage`:

   ```bash
   # no Mac
   scp ~/Downloads/<certificado>.pfx helpflux:/tmp/a1.pfx
   # no servidor
   sudo install -d -m 0750 -o deploy -g www-data /var/lib/notas
   sudo install -m 0640 -o deploy -g www-data /tmp/a1.pfx /var/lib/notas/certificado-a1.pfx
   shred -u /tmp/a1.pfx
   ```

   Se o `nacional:certificado` disser "formato antigo", é o .pfx cifrado com
   RC2, que o OpenSSL 3 do PHP não abre. Desde 09/12/2026 o app tenta pelo
   `openssl pkcs12 -legacy` da linha de comando (o do Ubuntu 22.04 lê;
   `NACIONAL_OPENSSL` aponta outro binário). Se nem assim, reexporte no Mac:
   `openssl pkcs12 -legacy -in velho.pfx -nodes -out a1.pem`, depois
   `openssl pkcs12 -export -in a1.pem -out novo.pfx` e `rm -P a1.pem`. Pela
   aba, a conversão é automática.

2. **O `.env`**, editado no servidor (a senha nunca passa pelo chat nem por
   commit):

   ```
   NACIONAL_CERTIFICADO=/var/lib/notas/certificado-a1.pfx
   NACIONAL_CERTIFICADO_SENHA=<senha do .pfx>
   NACIONAL_AMBIENTE=producao
   NACIONAL_SERIE=00001
   ```

   Depois `php artisan config:cache`. O arquivo do `.env` só vale para a
   HelpFlux; outra empresa envia o dela pela aba. O `NACIONAL_SERIE` só
   criou a série da HelpFlux na migração de 10/12/2026: desde então a série
   é a de `empresas.serie_dps`, e mudar o `.env` não a muda.

3. **Conferir sem emitir nada** (como `deploy`, em `/var/www/notas`):

   ```bash
   php artisan nacional:certificado            # titular, CNPJ e validade
   php artisan nacional:testar --so-validar    # monta, assina e valida a DPS
   php artisan nacional:testar                 # emite e cancela na produção restrita
   ```

   O `nacional:testar` só fala com a produção restrita, mesmo com
   `NACIONAL_AMBIENTE=producao`, e nota de lá não tem valor fiscal. Os
   arquivos ficam em `storage/app/private/nacional-teste/` para comparar o
   DANFSe com o de uma nota do portal (`pdftotext -layout`). O tomador de
   teste é o CNPJ público do Banco do Brasil, com endereço em Brasília: lá
   também o documento precisa existir na Receita e o município bater com o
   cadastro. Se uma volta parar no meio, `--cancelar=<chave>` cancela a nota
   que ficou. Feito do Mac em 09/12/2026: emissão, consulta e cancelamento
   funcionaram nos três perfis. O DANFSe não depende do servidor nem do
   ADN (a API dele está suspensa desde a NT 008): sai do XML, aqui, e o
   `nacional:testar` grava o dele em `danfse.pdf`.

   Se a conexão der `cURL error 60`, o certificado do servidor da Sefin não
   fecha com as autoridades do Ubuntu: salve a cadeia dele num PEM fora do
   app e aponte `NACIONAL_CADEIA_DO_SERVIDOR` para o arquivo. Um 403 é o
   nosso certificado recusado (vencido, de outro CNPJ ou sem cadastro).

4. **A virada**: `FISCAL_EMISSOR=nacional` e `php artisan config:cache`. A
   primeira nota real de cada perfil é conferida campo a campo contra o
   gabarito do portal (CLAUDE.md, "Validar uma nota"). Para voltar, basta
   `FISCAL_EMISSOR=notaas`: só as notas novas mudam de caminho, e as que
   nasceram no nacional continuam sendo consultadas e canceladas por ele,
   então o certificado fica no lugar.

A reserva do E0657 (desde 10/12/2026) vem ligada sem nada no `.env`: a nota
recusada no 1.02 pela regra de retenção do município vai de novo no 1.01,
em `https://sefin.nfse.gov.br/SefinNacional`. Para desligar,
`NACIONAL_RESERVA_E0657=false` e `php artisan config:cache`; as notas que já
saíram no 1.01 continuam sendo consultadas e canceladas por lá.

Depois da virada:

- O XML e o DANFSe de cada nota ficam em `storage/app/private/nfse/` e saem
  por link assinado sem validade (`/documentos/{nota}/{pdf|xml}`). O backup
  das 03:00 é só do banco; se os arquivos se perderem, a chave de acesso
  traz o XML de volta da Sefin, e o DANFSe é gerado dele de novo. **Trocar
  o `APP_KEY` quebra os links já enviados aos clientes.**
- O certificado A1 vale um ano. A troca é pela aba Certificado (abaixo).
  Pelo arquivo, é refazer o passo 1 com o novo (a senha muda junto, se
  mudar) e rodar `nacional:certificado`; o aviso some em até uma hora.
- O contador "Notaas neste mês" passa a contar só as notas que foram pela
  Notaas.
- Nota de software ou desenvolvimento precisa do endereço inteiro do tomador
  no portal (E0239). Os SaaS não mandam o IBGE: na criação, o
  `EnderecoDoTomador` busca o CNPJ na Receita (ou o CEP no ViaCEP, para CPF).
  A nota que ainda assim ficar sem endereço vai pela Notaas, com um aviso no
  log (`laravel.log`, "vai pela Notaas"), então a Notaas continua ligada.
- A produção usa o leiaute 1.02 em `https://sefin.nfse.gov.br/v2`.


### O certificado pela aba (09/12/2026)

A aba **Certificado** (só admin, e pede a senha do login de novo a cada
3 horas) mostra o certificado em uso, de onde ele vem (aba ou arquivo do
`.env`), a validade e a impressão digital, e tem o botão "Conferir com a
Sefin" (uma consulta, sem emitir nada). Para trocar, envie o .pfx ou .p12
com a senha. Antes de o novo entrar, nesta ordem:

1. a senha abre o arquivo (o formato antigo, RC2, é convertido);
2. o CNPJ é o da empresa de quem envia (cada empresa tem o seu certificado
   desde a fase 2 do multiempresa; o da HelpFlux é o `FISCAL_CNPJ`);
3. já começou a valer e não venceu;
4. não é o mesmo em uso e não vence antes dele (para não subir o antigo);
5. a Sefin do ambiente configurado aceita a conexão com ele.

Qualquer recusa deixa o atual em uso. Na troca, o .pfx (reexportado em
AES-256) e a senha vão cifrados para `certificados_a1`; o anterior perde o
arquivo e a senha e fica só no histórico (titular, validade, quem enviou).
A senha nunca volta ao formulário nem vai para log.

Cuidados:

- **O `APP_KEY` cifra o certificado.** Trocá-lo deixa o guardado ilegível
  (a aba e o aviso dizem isso) e quebra os links de documento. Se precisar
  trocar, envie o certificado de novo pela aba logo depois.
- Depois da primeira troca pela aba, `NACIONAL_CERTIFICADO`,
  `NACIONAL_CERTIFICADO_SENHA` e o arquivo em `/var/lib/notas` podem sair
  (`shred -u` no arquivo e `config:cache`). Enquanto ficarem, valem só se o
  banco cair.
- O backup off-site das 03:00 leva o certificado cifrado; sem o `APP_KEY`
  (que está só no `.env` do servidor) ele não abre.

**Avisos.** A partir de 30 dias antes do vencimento
(`dias_de_aviso_do_certificado` em `config/fiscal.php`), todo admin vê uma faixa no topo de
todas as telas (vermelha na última semana, vencido ou com problema) e um
ponto na aba. O `nacional:avisar-certificado` roda às 08:00 de Brasília e
manda e-mail aos admins a 30, 15, 7, 3, 2 e 1 dia e no dia do vencimento,
toda semana depois de vencido e todo dia se o certificado não abrir.
**O e-mail depende do `MAIL_*` do `.env`**: com `MAIL_MAILER=log` (o padrão)
nada sai, e a aba avisa. Para conferir a entrega, como `deploy`:

```bash
php artisan nacional:avisar-certificado --testar
```

## Ligar um SaaS à API

A API e o retorno assinado estão no código (spec §5). Ligados em 13/10/2026:
aplicação 1, Hotel em Dia (`hotelemdia`, perfil `software`), e aplicação 2,
TreinaEdu (`treinaedu`, perfil `software`). Para ligar outro SaaS, como
`deploy`, em `/var/www/notas`:

1. `QUEUE_CONNECTION=database` no `.env` e `php artisan config:cache`. Sem
   isso o retorno sai uma vez só, sem as três tentativas.
2. Criar a aplicação. Chave e segredo aparecem uma vez só; vão direto para o
   `.env` do SaaS:

   ```bash
   php artisan aplicacoes:criar "Hotel em Dia" hotelemdia software https://<dominio-do-saas>/webhooks/notas
   ```

3. Primeira cobrança real conferida de ponta a ponta: nota emitida, retorno
   `nota.emitida` recebido e assinatura conferida no SaaS, `nota.documentos`
   com o PDF.

Trocar a chave: criar outra aplicação com a mesma origem, apontar o SaaS para
ela e então `php artisan aplicacoes:revogar <id da antiga>`.

A nota da API fecha pelo webhook, e o retorno sai dele. Se o webhook não
chegar, a reconciliação fecha em até 5 minutos e o retorno sai dela.

## A virada do TreinaEdu (13/10/2026)

Feita: o TreinaEdu emite pela plataforma (`NFSE_DRIVER=plataforma`, PR #930 de
lá), com o retorno em `https://treinaedu.com/nfse/plataforma/webhook`.
**Rollback:** `NFSE_DRIVER=notaas` no `.env` do TreinaEdu, depois
`config:cache` e `queue:restart`, como `deploy`.

Falta:

1. Conferir a primeira nota real do TreinaEdu de ponta a ponta: emitida aqui,
   `nota.emitida` e `nota.documentos` recebidos lá, PDF na tela do cliente.
2. Apagar o endpoint antigo do TreinaEdu no painel da Notaas, quando não
   houver mais nota emitida pelo caminho antigo em `processando`.
3. Relaxar a reconciliação para a cadência de rede de segurança (hourly, com
   a janela padrão de 30 minutos).
