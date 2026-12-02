#!/bin/sh
# Entrada da API em PRODUÇÃO: espera o MySQL, gera as chaves JWT (volume persistente), sincroniza o
# schema, aquece o cache e cria a Futura Tintas na 1ª subida (idempotente).
set -e
cd /var/www/html

echo "[futura] aguardando o MySQL…"
i=0
until php -r 'try { new PDO(getenv("DATABASE_PDO_DSN"), getenv("MYSQL_USER"), getenv("MYSQL_PASSWORD")); exit(0); } catch (Throwable $e) { exit(1); }'; do
  i=$((i+1)); [ "$i" -gt 60 ] && { echo "[futura] MySQL não respondeu em 2 min"; exit 1; }; sleep 2
done

if [ ! -f config/jwt/private.pem ]; then
  echo "[futura] gerando chaves JWT…"
  php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction
fi
chown -R www-data:www-data config/jwt && chmod 640 config/jwt/*.pem || true

# Sem migrations ainda (herdado do Zeus): o schema segue as entidades. Antes de mudar entidade em
# produção, faça backup (deploy/backup.sh) — ver docs/DEPLOY.md.
php bin/console doctrine:schema:update --force --no-interaction

php bin/console cache:clear --no-interaction
php bin/console cache:warmup --no-interaction

if [ "${FUTURA_SEED:-1}" = "1" ]; then
  if [ -z "${FUTURA_ADMIN_EMAIL}" ] || [ -z "${FUTURA_ADMIN_PASSWORD}" ]; then
    echo "[futura] FUTURA_ADMIN_EMAIL/FUTURA_ADMIN_PASSWORD não definidos — seed não executado"
  elif [ -f data/futura/seed.json ]; then
    php bin/console app:futura:seed --admin="${FUTURA_ADMIN_EMAIL}" --no-interaction
  else
    echo "[futura] data/futura/seed.json não encontrado — envie os dados (deploy/enviar-dados.sh) e reinicie"
  fi
fi

chown -R www-data:www-data var
echo "[futura] pronto"
exec apache2-foreground
