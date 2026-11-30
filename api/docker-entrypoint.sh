#!/bin/sh
set -e

cd /var/www/html

# Instala dependências na 1ª subida (vendor é volume nomeado → persiste entre boots).
if [ ! -f vendor/autoload.php ]; then
    echo "[entrypoint] composer install… (1ª vez demora alguns minutos)"
    composer install --no-interaction --prefer-dist
fi

# Gera o par de chaves JWT se ainda não existe.
if [ ! -f config/jwt/private.pem ]; then
    echo "[entrypoint] gerando chaves JWT…"
    php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction || true
fi

# Cria/atualiza o schema a partir das entidades (dev). Não fatal: se falhar, o apache sobe
# mesmo assim e o erro fica no log (ex.: MySQL ainda subindo, ou mapping a conferir).
echo "[entrypoint] sincronizando schema (doctrine:schema:update)…"
php bin/console doctrine:schema:update --force --no-interaction || \
    echo "[entrypoint] schema:update adiado — rode manualmente depois (veja o erro acima)"

# Empresa de demonstração (planilha Odin) — idempotente: não faz nada se já existir.
if [ "${ZEUS_SEED_DEMO:-1}" = "1" ]; then
    php bin/console app:zeus:seed-demo --no-interaction || echo "[entrypoint] seed-demo adiado (veja o erro acima)"
fi

# Permite ao apache escrever em var/ (cache/log).
mkdir -p var && chown -R www-data:www-data var || true

echo "[entrypoint] pronto — subindo apache em :80"
exec apache2-foreground
