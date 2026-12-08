#!/usr/bin/env bash
#
# O deploy de cada merge. Desde 08/12/2026 o deploy/deploy-manual.sh manda
# ESTE arquivo, do repositório, para rodar no servidor como deploy:
# a cópia em /home/deploy/deploy-notas.sh fica para o GitHub Actions, quando
# ele voltar a rodar.
#
# Instalação/atualização na VPS:
#   curl -fsSL https://raw.githubusercontent.com/jfbritto/notashelpflux/main/deploy/deploy-notas.sh -o /home/deploy/deploy-notas.sh
#   chown deploy:deploy /home/deploy/deploy-notas.sh && chmod 755 /home/deploy/deploy-notas.sh
set -euo pipefail

cd /var/www/notas

echo ">> Atualizando o codigo..."
git fetch origin main
git reset --hard origin/main

echo ">> Dependencias PHP..."
composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev

# A migração logo depois do composer, e não depois do build do Vite: entre o
# git reset e o migrate o código novo roda sobre o banco antigo, e uma coluna
# nova que ele já usa derrubaria a emissão nesse meio tempo (revisão de
# 08/12/2026). Por isso toda migração precisa servir também ao código
# anterior.
echo ">> Migracoes..."
php artisan migrate --force

echo ">> Assets..."
npm ci && npm run build

echo ">> Caches..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Permissões: mesmo remédio do TreinaEdu (12/08/2026). O chown não entra
# porque deploy não pode mudar grupo; o setgid das pastas resolve o grupo dos
# arquivos novos, aqui só se garante a escrita. Sem reload de fpm (o opcache
# revalida sozinho) e sem supervisor (não há worker de fila na fase 1).
echo ">> Permissoes..."
chmod -R g+w storage bootstrap/cache || echo "AVISO: permissao nao ajustada"
find storage bootstrap/cache -type d -exec chmod g+s {} \; || echo "AVISO: setgid nao aplicado"

echo ">> Deploy das notas completo"
