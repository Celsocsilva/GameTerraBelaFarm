# Publicar o backend em https://skyplan.com.br/terrabelafarm_app

Passo a passo para hospedagem compartilhada com cPanel (ou painel parecido), **sem SSH e sem Composer**.
Leva uns 20 minutos. Nada aqui foi executado no servidor: cada passo é seu.

Resultado esperado: `https://skyplan.com.br/terrabelafarm_app/api/v1/health` respondendo
`{"status":"ok", ...}`.

## 0. Antes de começar

- No painel, em **Select PHP Version** (ou MultiPHP Manager), deixe o domínio em **PHP 8.1 ou mais novo**
  com as extensões `pdo_mysql`, `openssl`, `curl`, `mbstring` e `json` ligadas.
- Em **phpMyAdmin**, veja a versão do servidor na tela inicial: o ideal é **MySQL 8.0+** (MariaDB 10.6+ também deve servir).
- Gere o pacote no seu computador, dentro da pasta `backend` do projeto: `php bin/package.php`
  (ou use o zip que veio pronto: `terrabelafarm-backend-AAAAMMDD.zip`).

## 1. Banco de dados

1. **MySQL Databases** → crie um banco (ex.: `usuario_tbf`) e um usuário (ex.: `usuario_tbfapi`) com senha forte.
2. Adicione o usuário ao banco com **ALL PRIVILEGES** (só neste banco).
3. Anote: nome do banco, usuário, senha e host (quase sempre `localhost`).

## 2. Enviar os arquivos

1. **File Manager** → vá para a pasta do usuário (a que **contém** `public_html`, ex.: `/home/usuario`).
2. **Upload** do zip e **Extract** ali mesmo. Vão aparecer:
   - `public_html/terrabelafarm_app/` com `index.php`, `.htaccess` e `app-path.php` (os únicos arquivos públicos);
   - `terrabelafarm_app/` **fora** do `public_html` (código, migrations, `.env.example`).
3. Se o `skyplan.com.br` usar outra pasta raiz (domínio adicional), mova `terrabelafarm/` para dentro dela e
   ajuste `app-path.php` para o caminho absoluto de `terrabelafarm_app` (ex.: `return '/home/usuario/terrabelafarm_app';`).
4. Ative **Show Hidden Files** no File Manager para ver `.htaccess` e `.env`.
5. Dê permissão de escrita (755 ou 775) em `terrabelafarm_app/storage`, `storage/logs` e `storage/cache`.

> Se a hospedagem não permitir nada fora do `public_html`, coloque `terrabelafarm_app` dentro de
> `public_html/terrabelafarm_app/_app`, edite `app-path.php` para `return __DIR__ . '/_app';` e confira que
> `https://skyplan.com.br/terrabelafarm_app/_app/.env` responde **403** (o `.htaccess` da pasta bloqueia tudo).

## 3. Configurar o `.env`

1. Em `terrabelafarm_app/`, copie `.env.example` para `.env` e edite:
   - `APP_ENV=production`
   - `APP_KEY=` 64 caracteres hexadecimais aleatórios. Gere no seu PC com
     `php -r "echo bin2hex(random_bytes(32));"`. **Guarde num cofre de senhas**: trocar depois derruba todas as sessões e os visitantes perdem o acesso.
   - `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST` do passo 1.
2. Deixe Google, Facebook e Google Play vazios por enquanto: essas rotas respondem 503 até serem configuradas.
3. Nunca coloque o `.env` no Git nem dentro do `public_html`.

## 4. Criar as tabelas (phpMyAdmin)

1. **phpMyAdmin** → selecione o banco do passo 1 → **Importar**.
2. Importe, nesta ordem, um de cada vez:
   1. `terrabelafarm_app/database/migrations/001_core.sql`
   2. `terrabelafarm_app/database/migrations/002_seed_remote_config.sql`
   (baixe-os pelo File Manager ou use os arquivos do zip no seu PC).
3. Confira: 20 tabelas e, em `schema_migrations`, as linhas `001_core` e `002_seed_remote_config`.
4. Futuras migrations (`003_...`) seguem o mesmo caminho, **sempre com backup antes** (phpMyAdmin → Exportar).

## 5. Testar

No navegador ou no terminal do seu PC:

```bash
curl https://skyplan.com.br/terrabelafarm_app/api/v1/health
curl -X POST https://skyplan.com.br/terrabelafarm_app/api/v1/auth/guest -H "Content-Type: application/json" -d "{}"
curl "https://skyplan.com.br/terrabelafarm_app/api/v1/config?client_version=0.3.0"
```

- `health` deve mostrar `"schema_version":"006_apple_login"` (ou a migration mais recente) e `"environment":"production"`.
- `auth/guest` deve devolver `player_id`, `guest_secret` e `access_token` (é uma conta de teste; pode ignorar).
- Confira que estes endereços **não** abrem (403/404): `/terrabelafarm/app-path.php`, `/terrabelafarm/.htaccess`, `/terrabelafarm_app/.env`.
- Se `/api/v1/me` com o token responder 401 mesmo com token válido, a hospedagem está descartando o
  cabeçalho `Authorization`; o `.htaccess` já trata o caso comum. Me avise se acontecer.
- Erro 503 `service_unavailable`: confira `.env` (APP_KEY com 64 caracteres, dados do banco) e o log de erros do PHP no painel.

## 6. Cron (manutenção)

**Cron Jobs** → a cada 15 minutos:

```text
*/15 * * * *  php /home/usuario/terrabelafarm_app/bin/cron.php >/dev/null 2>&1
```

(Se o painel pedir o caminho do PHP, algo como `/usr/local/bin/php` ou `/opt/cpanel/ea-php83/root/usr/bin/php`.)
Ele finaliza compras pendentes na Google, roda as regras de benefício ativas, envia as campanhas push agendadas,
recalcula as métricas do painel, expira benefícios, limpa sessões (jogo e backoffice) e rate limit e faz o purge das contas com exclusão vencida.

## 6b. Atualizar uma instalação existente (sem SSH)

**Automático:** copie `deploy.local.example.json` para `deploy.local.json` (fica fora do Git), preencha host e usuário FTP e rode, na pasta `backend`:
`php bin/ftp-deploy.php` (simulação), `php bin/ftp-deploy.php --check` (confere pastas e `.env`) e
`php bin/ftp-deploy.php --go --migrate` (envia por FTPS, roda as migrations pelo instalador de uso único, apaga o instalador e testa o `health`).
Acrescente `--admin-email=EMAIL --admin-name=NOME` para criar o primeiro administrador. O script nunca envia nem apaga o `.env` e não sobrescreve o `app-path.php`.

**Manual:**

1. Envie por FTP o conteúdo novo de `terrabelafarm_app/` (sem apagar o `.env`) e de `public_html/terrabelafarm_app/` (sem sobrescrever o `app-path.php`).
2. Gere um token aleatório (`php -r "echo bin2hex(random_bytes(24));"`), salve em `public_html/terrabelafarm_app/install_token.txt` e envie `deploy/web_install.php` como `install_<hex>.php`.
3. Abra uma vez: `https://skyplan.com.br/terrabelafarm_app/install_<hex>.php?token=TOKEN`
   - `&admin_email=EMAIL&admin_name=NOME` cria o primeiro administrador do backoffice e mostra o link de configuração de senha (uso único, 72 h);
   - `&purge_before=2026-11-27T23:59:59Z` apaga jogadores de teste sem save, sem ledger e sem compra criados antes do instante.
4. O instalador apaga a si mesmo e o token. Confira por FTP que nenhum dos dois sobrou.
5. Backoffice: `https://skyplan.com.br/terrabelafarm_app/admin/` (guia em `docs/BACKOFFICE.md`).

No `.env` de produção, atrás da Cloudflare use `TRUST_PROXY=cloudflare` e, para o link do backoffice, `APP_URL=https://skyplan.com.br/terrabelafarm_app`.

## Mudança de pasta (01/12/2026): API em `/terrabelafarm_app`, site em `/terrabelafarm`

Uma vez, na produção (cPanel → File Manager), nesta ordem:

1. Renomeie `public_html/terrabelafarm` para `public_html/terrabelafarm_app` (a API e o backoffice passam a responder em
   https://skyplan.com.br/terrabelafarm_app). O banco, o `.env.production` e os backups vão juntos; nada muda no MySQL.
2. Envie o `.env.production` do QA (já com `APP_URL=https://skyplan.com.br/terrabelafarm_app`, Google e Facebook) para
   `public_html/terrabelafarm_app/` e os arquivos novos desta entrega (ou o zip da pasta inteira).
3. Crie `public_html/terrabelafarm` e envie o conteúdo de `C:\xampp\htdocs\terrabelafarm` (site institucional: `index.html`, `.htaccess`, `img/`).
4. Se houver Cron Job, troque o caminho para `.../public_html/terrabelafarm_app/bin/cron.php`.
5. Confira: https://skyplan.com.br/terrabelafarm_app/api/v1/health (ok), https://skyplan.com.br/terrabelafarm/ (site) e
   https://skyplan.com.br/terrabelafarm_app/.env.production (403).

APKs antigos (0.4.0 e anteriores) apontavam para `/terrabelafarm/api/v1` e deixam de falar com o servidor depois do passo 1;
use o APK novo.

## Publicar zipando a pasta do QA (caminho recomendado)

A mesma pasta serve para QA e produção. O ambiente é escolhido pelo endereço do site
(`config/environments.php`): `localhost`/rede interna usa `.env.local`; `skyplan.com.br` usa `.env.production`.
Um `Host: localhost` forjado vindo da internet continua sendo produção.

1. **Uma vez:** em `C:\xampp\htdocs	errabelafarm_app\.env.production`, preencha `DB_NAME`, `DB_USER`, `DB_PASSWORD`
   (cPanel → MySQL Databases) e o **`APP_KEY` original da produção** (o que já estava no `.env` do servidor).
2. Atualize o QA: `php bin/local-deploy.php C:/xampp/htdocs/terrabelafarm_app` e teste em http://localhost/terrabelafarm_app.
3. Zipe **o conteúdo** de `C:\xampp\htdocs	errabelafarm_app`, inclusive os arquivos que começam com ponto
   (`.htaccess`, `.env.local`, `.env.production`). O zip tem senhas: não envie por e-mail nem deixe em pasta compartilhada.
   A pasta `storage` (logs, cache e backups do QA) pode ficar fora do zip; se for junto, não atrapalha.
4. cPanel → File Manager → `public_html/terrabelafarm_app` → Upload do zip → **Extract** (sobrescrever) → apague o zip.
5. Abra https://skyplan.com.br/terrabelafarm_app/api/v1/health. Na primeira abertura o servidor **faz backup e aplica
   sozinho as migrations pendentes** (`Ops\AutoMigrate`); pode responder 503 "Atualizando" por alguns segundos.
   `schema_version` deve mostrar a última migration e `environment` = `production`.
6. Confira que https://skyplan.com.br/terrabelafarm_app/.env.production e `/src/App.php` respondem **403**.
7. Backoffice → **Sistema e backup → Banco de dados**: aplicadas/pendentes, a última atualização automática
   (com o nome do backup) e um botão para aplicar de novo se algo falhou.

**Migration importada pela metade no phpMyAdmin:** não precisa desfazer. O atualizador pula o que já existe
(tabela, coluna, índice, linha) e cria só o que faltou. Qualquer outro erro para tudo e aparece no backoffice.

Desligar a atualização automática: `AUTO_MIGRATE=0` no `.env` do ambiente. Forçar um ambiente: `SetEnv TBF_ENV staging`
no `.htaccess`. Na linha de comando (cron), sem `TBF_ENV`: Windows = local, Linux = produção.

## QA local (XAMPP)

Tudo numa pasta só, `C:\xampp\htdocs	errabelafarm_app` (http://localhost/terrabelafarm_app): `index.php`, `.htaccess`,
`app-path.php` (`return __DIR__;`), `.env.local`, `.env.production` e as pastas internas `src`, `bin`, `config`,
`database`, `docs`, `storage`. O `.htaccess` da raiz devolve 403 para essas pastas e para `.env*`, `.md`, `.sql`,
`.json`, `.log`; cada pasta interna tem ainda o próprio `.htaccess` "negar tudo". Atualizar:
`php bin/local-deploy.php C:/xampp/htdocs/terrabelafarm_app` (não mexe nos `.env*`). Exige Apache com
`AllowOverride All` (padrão do XAMPP e do cPanel).

**Atualização automática do QA:** rode uma vez `sh tools/qa/install_hooks.sh` (na raiz do repositório). Depois de cada
commit, merge/pull, troca de branch ou rebase, o Git chama `tools/qa/sync_qa.sh`, que publica o backend em
`C:/xampp/htdocs/terrabelafarm_app` e o `site/` em `C:/xampp/htdocs/terrabelafarm` (os `.env*` não são tocados; as migrations
rodam sozinhas na primeira chamada à API). `TBF_QA_SYNC=0` desliga numa operação. O Apache e o MySQL do XAMPP precisam estar ligados.

## 7. Depois, quando for ligar cada integração

| Integração | O que preencher no `.env` | Onde obter |
| --- | --- | --- |
| Login Google | `GOOGLE_CLIENT_IDS` (client ID Web usado pelo Credential Manager) | Google Cloud Console → Credenciais |
| Login Facebook | `FACEBOOK_APP_ID`, `FACEBOOK_APP_SECRET` | Meta for Developers |
| Google Play Billing | `GOOGLE_PLAY_SERVICE_ACCOUNT_FILE` = caminho absoluto de um JSON guardado em `terrabelafarm_app/credentials/` | Play Console → Acesso à API (conta de serviço com permissão de pedidos) |
| Push FCM | `FCM_SERVICE_ACCOUNT_FILE` (JSON da conta de serviço do Firebase com papel de envio do FCM, em `terrabelafarm_app/credentials/`) e opcional `FCM_PROJECT_ID` | Firebase Console → Configurações do projeto → Contas de serviço |
| RTDN | `RTDN_AUDIENCE` e `RTDN_SERVICE_ACCOUNT_EMAIL` da assinatura push autenticada | Google Cloud Pub/Sub → assinatura push para `https://skyplan.com.br/terrabelafarm_app/api/v1/iap/google/rtdn` |

Produtos de compra entram pelo backoffice (Produtos → Nova versão) quando os SKUs existirem no Play Console.

## Backup e restauração (TBF-MVP-12)

- O cron faz **1 backup por dia** em `terrabelafarm_app/storage/backups/` (SQL compactado, fora do public_html, mantém 14; `BACKUP_KEEP`). Com `BACKUP_ENCRYPTION_KEY` (64 hex) o arquivo sai criptografado (`.enc`): guarde a chave fora do servidor, sem ela o backup não abre.
- Backup manual: backoffice → Sistema e backup → Fazer backup agora.
- **Restaurar** (sem SSH): baixe o `.sql.gz` por FTP; no cPanel crie um banco vazio; phpMyAdmin → Importar o arquivo; confira o painel apontando um `.env` de teste para ele; só então troque `DB_NAME` no `.env` de produção. Com SSH: `php bin/restore.php ARQUIVO --confirm` (aceita `.enc`).
- A restauração é testada a cada versão (`tests/run.php`: tabelas idênticas por CHECKSUM TABLE depois de restaurar num banco vazio).
- Desempenho: `php bin/bench.php 20000` (só em banco de teste) mede as consultas críticas e falha se alguma varrer tabela grande.

## Desfazer

- Tirar do ar: renomeie `public_html/terrabelafarm_app/index.php` (a API para na hora).
- Voltar o banco: importe o backup exportado antes da migration.
- Remover tudo: apague `public_html/terrabelafarm_app/`, `terrabelafarm_app/` e o banco.
