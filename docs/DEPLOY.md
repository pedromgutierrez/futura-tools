# Deploy na VPS (Hostinger)

Um domínio só, com HTTPS automático. O **Caddy** serve o front compilado e repassa `/api` para a API (Symfony/Apache). O **MySQL** não tem porta aberta para fora, e há um backup diário às 03:00. Tudo sobe com Docker Compose (`deploy/docker-compose.prod.yml`).

```
Internet ──443──▶ web (Caddy + front)  ──/api──▶ api (PHP 8.3/Apache) ──▶ mysql (volume)
                                                  worker-recalculo (02:00) · backup (03:00)
```

## 0. O que você precisa ter

| Item | Observação |
|---|---|
| VPS Hostinger | KVM 1 (1 vCPU, 4 GB) já roda; KVM 2 dá folga. **Ubuntu 24.04** (pode ser o template "Ubuntu + Docker") |
| Domínio ou subdomínio | Ex.: `precos.futuratintas.com.br`, com **registro A** para o IP da VPS (no DNS do domínio ou no hPanel) |
| Acesso SSH | Root ou usuário com sudo; sua chave pública cadastrada no hPanel (VPS → SSH keys) |
| Dados da Futura | Gerados no seu computador (passo 3). Não vão para o git |

## 1. Preparar a VPS (uma vez)

```bash
scp deploy/bootstrap-vps.sh root@IP_DA_VPS:
ssh root@IP_DA_VPS 'bash bootstrap-vps.sh'
```

O script:
- instala Docker;
- libera só as portas 22, 80 e 443 no firewall;
- cria 2 GB de swap;
- cria o usuário `futura` e a pasta `/opt/futura-tools`.

## 2. Código na VPS

O repositório é privado. Use uma **deploy key** (só leitura):

```bash
ssh futura@IP_DA_VPS
ssh-keygen -t ed25519 -f ~/.ssh/futura_deploy -N ""
cat ~/.ssh/futura_deploy.pub
```

Cadastre a chave em GitHub → `futura-tools` → Settings → Deploy keys. Depois:

```bash
GIT_SSH_COMMAND="ssh -i ~/.ssh/futura_deploy" git clone git@github.com:pedromgutierrez/futura-tools.git /opt/futura-tools
cd /opt/futura-tools && git config core.sshCommand "ssh -i ~/.ssh/futura_deploy"
cp deploy/.env.prod.example deploy/.env.prod && nano deploy/.env.prod
```

No `.env.prod`, use `openssl rand -hex 32` para `MYSQL_ROOT_PASSWORD`, `MYSQL_PASSWORD`, `APP_SECRET` e `JWT_PASSPHRASE`. Segredos em hexadecimal evitam problema com caractere especial na URL do banco.

`FUTURA_ADMIN_EMAIL` e `FUTURA_ADMIN_PASSWORD` (mínimo de 10 caracteres) definem o **único usuário criado na 1ª subida**, com perfil de pricing. Em produção **não** são criados os usuários de demonstração.

## 3. Dados da Futura (do seu computador)

```bash
cd api
python3 tools/futura/build_seed.py ~/Downloads/Vendas_2026.xlsx
python3 tools/futura/build_compras.py ~/Downloads/Vendas_2026.xlsx   # ficha do cliente
python3 tools/futura/extract_artifact.py ~/Downloads/Futura_Tintas___Novos_clientes.html
cd .. && deploy/enviar-dados.sh futura@IP_DA_VPS
```

São cerca de 62 MB: clientes, custos e as 170 mil lojas do CNPJ. Vão por `rsync` para `/opt/futura-tools/api/data/futura/`, que a API lê somente leitura.

## 4. Subir

```bash
ssh futura@IP_DA_VPS 'cd /opt/futura-tools && deploy/deploy.sh'
```

Na primeira vez:
- o build demora de 5 a 10 minutos;
- o Caddy pede o certificado (o domínio já precisa apontar para a VPS);
- a API cria o schema, gera as chaves JWT e carrega a Futura Tintas.

O script termina quando `https://DOMÍNIO/health` responde.

**Usuários dos negociadores:**

```bash
docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod exec api \
  php bin/console app:create-user joao@futuratintas.com.br 'SenhaForte123' ROLE_COMERCIAL --company=futura-tintas --papel=NEGOCIADOR
```

Papéis possíveis: `NEGOCIADOR`, `SUPERVISOR`, `GERENTE` e `DIRETOR`. Pricing usa `ROLE_PRICING`.

> O comercial vê só os clientes da **própria carteira** (o "dono" do cliente). Na carga inicial, todos ficam com o 1º negociador. A distribuição por negociador depende do mapa código → pessoa (pendência com a Futura).

## 5. Rotina

| Tarefa | Comando (na VPS, em `/opt/futura-tools`) |
|---|---|
| Atualizar o sistema | `deploy/deploy.sh` (faz backup, `git pull`, build e sobe) |
| Dados novos da Futura | No computador: `deploy/enviar-dados.sh futura@IP`. Na VPS: `docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod exec api php bin/console app:futura:atualizar --simular` e, se o resumo estiver certo, rodar de novo sem `--simular` |
| Backup manual | `deploy/backup.sh`. Os automáticos ficam em `deploy/backups/`, últimos 14 |
| Restaurar backup | ver o cabeçalho de `deploy/backup.sh` |
| Logs | `docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.prod logs -f --tail=100 api web` |

**Cópia fora da VPS:** os backups ficam na própria VPS. Ative também o backup semanal da Hostinger (hPanel → VPS → Backups) ou copie `deploy/backups/` para outro lugar.

## Cuidados

- **Schema sem migrations** (herdado do Zeus). A API roda `doctrine:schema:update` a cada subida. Isso funciona para adicionar coluna, mas renomear ou remover campo pode apagar dado. O `deploy.sh` faz backup antes de subir. Migrations entram antes de dados importantes de produção (negociações reais).
- **O `composer.lock` ainda não existe.** O 1º build resolve as versões na hora. Depois do primeiro deploy que funcionar, copie o lock gerado para o repositório:

  ```bash
  docker compose ... exec api cat composer.lock > api/composer.lock
  ```

  Depois faça o commit, para os próximos builds serem idênticos.
- **LGPD:** a base de lojas tem telefone e e-mail públicos do CNPJ, e a carteira tem clientes. O acesso fica atrás de login. Não abra a porta do MySQL e não publique `data/futura`.
