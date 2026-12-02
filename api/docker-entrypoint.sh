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
# Espera o MySQL responder (na 1ª subida o banco demora e o nome "mysql" pode ainda não resolver).
echo "[entrypoint] aguardando o MySQL…"
i=0
until php bin/console dbal:run-sql "SELECT 1" --no-interaction >/dev/null 2>&1; do
    i=$((i+1)); [ "$i" -ge 60 ] && { echo "[entrypoint] MySQL não respondeu em 2 min"; break; }; sleep 2
done

echo "[entrypoint] sincronizando schema (doctrine:schema:update)…"
php bin/console doctrine:schema:update --force --no-interaction || \
    echo "[entrypoint] schema:update adiado — rode manualmente depois (veja o erro acima)"

# Futura Tintas — idempotente. Usa a base real (data/futura/seed.json, fora do git) se existir;
# senão, a amostra anonimizada dos testes.
if [ "${FUTURA_SEED:-1}" = "1" ]; then
    if [ -f data/futura/seed.json ]; then
        php bin/console app:futura:seed --no-interaction || echo "[entrypoint] seed Futura adiado (veja o erro acima)"
    else
        php bin/console app:futura:seed --amostra --no-interaction || echo "[entrypoint] seed Futura adiado (veja o erro acima)"
    fi
fi

# Empresa de demonstração do agro (planilha Odin) — desligada por padrão neste repositório.
if [ "${ZEUS_SEED_DEMO:-0}" = "1" ]; then
    php bin/console app:zeus:seed-demo --no-interaction || echo "[entrypoint] seed-demo adiado (veja o erro acima)"
fi

# Permite ao apache escrever em var/ (cache/log).
mkdir -p var && chown -R www-data:www-data var || true

echo "[entrypoint] pronto — subindo apache em :80"
exec apache2-foreground
