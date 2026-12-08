#!/usr/bin/env bash
#
# Deploy MANUAL das notas, rodado do Mac. Existe desde 08/12/2026: o GitHub
# Actions está sem créditos, e o deploy passou a sair daqui, como no
# HelpCheck, no TreinaEdu e no Nutriii.
#
# Faz o que o workflow .github/workflows/deploy.yml fazia, na mesma ordem:
#   1. confere que a pasta está na main, sem mudança local e igual à
#      origin/main (o servidor sobe a origin/main, então as duas precisam ser
#      o mesmo commit);
#   2. roda a suíte PHPUnit, que era o job "Tests" (pule com --sem-testes
#      quando ela acabou de rodar no mesmo commit);
#   3. roda no servidor, como o usuário deploy, o deploy/deploy-notas.sh
#      DESTE commit (copiado para um temporário; a cópia em /home/deploy fica
#      para o Actions): git reset para a origin/main, composer, migrate, build do
#      Vite (o servidor tem Node 20.20) e caches;
#   4. confere o commit no servidor, o /up e os erros de hoje no log.
#
# Uso, da raiz do repositório:
#   bash deploy/deploy-manual.sh               suíte e deploy
#   bash deploy/deploy-manual.sh --sem-testes  só o deploy
#
# A suíte usa o MySQL da porta 3306 do Mac (o do Docker fica na 3311 e o
# phpunit.xml força o banco notas_testing). O emissor falso é forçado pelo
# phpunit.xml: nenhuma nota de verdade sai daqui.
#
# O alias SSH é `helpflux` (DEPLOY_HOST troca) e entra como root; por isso
# todo comando no servidor vai por `su - deploy`: como root, o git não acha a
# deploy key e o artisan criaria arquivo que o php-fpm não escreve.
#
# Só o /up e o /login são pedidos ao site: o fail2ban do servidor bane por
# 24 h quem acumula 403/404 (CLAUDE.md da pasta de projetos, 15/11/2026).
set -euo pipefail

HOST="${DEPLOY_HOST:-helpflux}"
SITE="https://notas.helpflux.com.br"
APP="/var/www/notas"

com_testes=1
case "${1:-}" in
  "") ;;
  --sem-testes) com_testes=0 ;;
  -h|--help) awk 'NR == 1 { next } /^#/ { sub(/^# ?/, ""); print; next } { exit }' "$0"; exit 0 ;;
  *) echo "Opção desconhecida: $1 (veja --help)" >&2; exit 2 ;;
esac

passo() { printf '\n\033[1;34m== %s\033[0m\n' "$1"; }
ok() { printf '   \033[32mok\033[0m %s\n' "$1"; }
aviso() { printf '   \033[33maviso\033[0m %s\n' "$1"; }
falha() { printf '\n\033[1;31mPAROU:\033[0m %s\n' "$1" >&2; exit 1; }
como_deploy() { ssh -o BatchMode=yes "$HOST" "su - deploy -c $(printf '%q' "$1")"; }

cd "$(git rev-parse --show-toplevel)"

passo "Pré-condições"
[ "$(git rev-parse --abbrev-ref HEAD)" = "main" ] || falha "não está na main (git checkout main)."
[ -z "$(git status --porcelain --untracked-files=no)" ] || falha "há mudanças não commitadas em arquivos do repositório."
git fetch -q origin main
[ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] || falha "a main local difere da origin/main (git pull, ou falta o push)."
ok "main limpa e igual à origin/main ($(git rev-parse --short HEAD))"
ssh -o BatchMode=yes -o ConnectTimeout=10 "$HOST" true || falha "sem acesso SSH a $HOST."
ok "SSH em $HOST"

if [ "$com_testes" = 1 ]; then
  passo "Suíte PHPUnit (o job Tests do Actions)"
  DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=notas DB_PASSWORD=secret php artisan test \
    || falha "a suíte falhou. Nada foi para o servidor."
  ok "suíte verde"
fi

passo "Deploy no servidor (deploy/deploy-notas.sh deste commit)"
# Num arquivo temporário, e não pela entrada padrão (bash -s): um comando do
# script que lesse a entrada engoliria o resto dele. mktemp, e não um nome
# previsível, porque o /tmp é de todos.
tmp="$(ssh -o BatchMode=yes "$HOST" 'mktemp /tmp/deploy-notas.XXXXXX')"
[[ "$tmp" =~ ^/tmp/deploy-notas\.[A-Za-z0-9]+$ ]] || falha "não consegui criar o arquivo temporário no servidor."
ssh -o BatchMode=yes "$HOST" "cat > $tmp && chown deploy:deploy $tmp && chmod 700 $tmp" < deploy/deploy-notas.sh
set +e
como_deploy "bash $tmp"
resultado=$?
set -e
ssh -o BatchMode=yes "$HOST" "rm -f $tmp" || true
[ "$resultado" = 0 ] || falha "o deploy-notas.sh terminou com erro ($resultado). Veja a saída acima."

passo "Conferindo"
esperado="$(git rev-parse --short HEAD)"
servidor="$(como_deploy "cd $APP && git rev-parse --short HEAD" || true)"
[ "$servidor" = "$esperado" ] || falha "o servidor ficou em ${servidor:-?}, e a main está em $esperado."
ok "commit no servidor: $servidor"

http="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$SITE/up")"
[ "$http" = "200" ] && ok "/up responde 200" || aviso "/up respondeu $http"
http="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$SITE/login")"
[ "$http" = "200" ] && ok "/login responde 200" || aviso "/login respondeu $http"

# Só a contagem: o log tem dado de cliente, e nada dele sai do servidor.
erros="$(como_deploy "grep -c '^\[$(date +%F).*production.ERROR' $APP/storage/logs/laravel.log" || true)"
[ "${erros:-0}" = "0" ] && ok "erros hoje no laravel.log: 0" || aviso "erros hoje no laravel.log: $erros (ver $APP/storage/logs/laravel.log no servidor)"

printf '\n\033[1;32mDeploy manual concluído.\033[0m\n'
