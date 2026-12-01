# TBF-MVP-02 — login Google no Android, Facebook no servidor e nova estrutura de pastas

**Data:** 01/12/2026 · **Pedido:** Celso (client ID Google, App ID/segredo Facebook, renomear `terrabelafarm` → `terrabelafarm_app` e criar o site institucional em `terrabelafarm`, merge na main)

## Google

- Servidor: `GOOGLE_CLIENT_IDS` = client ID **Web** do projeto `terrabelafarm` no `.env.local` (QA) e `.env.production`
  (arquivos fora do Git). Conferido: token falso agora é recusado como `invalid_provider_token` (antes `provider_not_configured`).
- Jogo: `terrabela/auth/google_server_client_id` no `project.godot` (o client ID não é segredo; vai no app).
- **A chave secreta (client secret) não é usada** pelo login do app (ID token + Credential Manager) e não foi gravada em nenhum arquivo do projeto.
- Plugin Android `TerraBelaAuth` (`android-plugins/terrabela-auth`, Kotlin): Credential Manager com `GetSignInWithGoogleOption`
  (seletor de conta do Google), nonce gerado pelo jogo, sinal `google_result(ok, id_token, error)`. AAR em `addons/terrabela_auth/bin`;
  o addon `addons/terrabela_auth` acrescenta as dependências (`androidx.credentials` 1.3.0, `googleid` 1.1.1, coroutines 1.8.1)
  na exportação. Exportação Android passou a usar Gradle (`use_gradle_build=true`; template em `android/build`, fora do Git).
- APK conferido: manifest com `org.godotengine.plugin.v2.TerraBelaAuth`, classes do plugin, do Credential Manager e do `googleid` nos dex.

### Falta no Google Cloud (só o dono do projeto faz)

Criar um **ID do cliente OAuth do tipo Android** no mesmo projeto `terrabelafarm`:
- nome do pacote `com.terrabela.farm`;
- impressão digital SHA-1 do certificado que assina o APK de teste: `51:2F:D8:77:1D:E5:30:94:2E:F6:4D:CD:2F:49:95:5C:04:C3:52:BF`.
Com a tela de consentimento em "Teste", incluir as contas Google que vão testar. Sem esse cliente Android o seletor do Google responde erro de configuração.

## Facebook

- Servidor: `FACEBOOK_APP_ID` e `FACEBOOK_APP_SECRET` no `.env.local` e `.env.production` (fora do Git). Conferido: token falso
  recusado pelo Graph API do Facebook (`invalid_provider_token`).
- App: o botão continua "em breve". O Facebook SDK para Android exige também o **Client Token** do app (Meta for Developers →
  Configurações → Avançado) e o **hash da chave** cadastrado (Configurações → Básico → Android): `US/Ydx3lMJQu9k3NL0mVXATDUr8=`
  (do mesmo certificado acima), com pacote `com.terrabela.farm` e classe `com.godot.game.GodotApp`.

## Pastas (QA e produção iguais)

| Endereço | O que é |
| --- | --- |
| `/terrabelafarm_app` | API, backoffice e o código do backend (pasta única, pastas internas bloqueadas) |
| `/terrabelafarm` | site institucional estático (`site/` no repositório) |

QA: `C:\xampp\htdocs\terrabelafarm_app` e `C:\xampp\htdocs\terrabelafarm`. Jogo, scripts de publicação (`local-deploy`, `ftp-deploy` —
agora em pasta única, sem sobrescrever o `.htaccess` público), exemplos e documentação atualizados para `/terrabelafarm_app`.

## Testes

- Backend `php tests/run.php`: **384 verificações, 0 falhas** (antes 30 falhas de ambiente: valores falsos de provedor no `.env.test`
  local, chamadas `VAR=x php` que não funcionam no Windows — trocadas por `run_bin()` portátil —, banco de restauração ausente e
  o CHECK implícito `json_valid` do MariaDB contado como constraint sem descrição no dicionário de dados).
- Jogo: todos os smokes em `tools/*_smoke.gd` passam; `hud_smoke`, `shop_smoke` e `farm003_smoke` foram atualizados para a loja V2.
- `tools/account_save_smoke.gd` (conta, save, carteira) contra o QA no novo endereço.

## Facebook no app (01/12/2026, continuação)

- Meta: App ID `1719113143017648`, Graph API v27.0, modo Desenvolvimento, só `public_profile`. Plataforma Android cadastrada
  por Celso: pacote `com.terrabela.farm`, classe `com.godot.game.GodotAppLauncher` (activity-alias de lançamento do Godot 4.7),
  hash `US/Ydx3lMJQu9k3NL0mVXATDUr8=` (debug e release usam o mesmo `TerraBelaFarm.keystore`).
- Plugin `TerraBelaAuth`: `facebook_login()` com o Facebook Login SDK (`com.facebook.android:facebook-login:18.0.0`), sinal
  `facebook_result(ok, access_token, error)`, resultado recebido por `onMainActivityResult`.
- Exportação (`addons/terrabela_auth/export_plugin.gd`): App ID (`fb<id>`, para o Android não ler como inteiro) e Client Token
  vêm do `project.godot` (`terrabela/auth/facebook_app_id`, `facebook_client_token`, públicos por definição da Meta);
  `AutoLogAppEventsEnabled=false`, `AdvertiserIDCollectionEnabled=false` e remoção das permissões de publicidade que o SDK traz (`AD_ID`, `ACCESS_ADSERVICES_*`, Install Referrer). APK conferido com aapt2: só `INTERNET` e `ACCESS_NETWORK_STATE`. App Secret só no servidor.
- Jogo: `AuthProviders` só oferece o Facebook com plugin + App ID; o botão deixa de mostrar "em breve" sozinho.
- Servidor: `debug_token` usa `FACEBOOK_GRAPH_VERSION` (padrão `v27.0`, antes fixo em `v21.0`).
- Testes: backend 384 verificações, 0 falhas; 28 smokes do jogo passando. Teste no celular real: pendente (Celso).
