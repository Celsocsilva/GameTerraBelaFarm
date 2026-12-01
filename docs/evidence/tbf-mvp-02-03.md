# TBF-MVP-02 e TBF-MVP-03 — conta do jogador e save (lado do app)

**Data:** 30/11/2026 · **Pedido:** Celso ("termine o MVP 2 e na sequência o MVP 3 e publique local")
**Ambiente de teste:** QA local `http://localhost/TerraBelaFarm` (XAMPP, MariaDB 10.4, APP_ENV=local), Godot 4.7.2 headless, Windows 11.

## O que entrou

| Peça | Arquivo | Função |
| --- | --- | --- |
| Cliente da API | `scripts/services/api_client.gd` | HTTPS JSON, sem logar tokens; servidor por Project Settings (`terrabela/api/*`), `user://server.cfg` ou `TBF_API_URL` |
| Credenciais | `scripts/services/secure_store.gd` | segredo do visitante e refresh token cifrados (AES-256, chave do aparelho) em `user://account.dat`, gravação atômica |
| Sessão (autoload `Session`) | `scripts/services/session_service.gd` | visitante sem cadastro, reentrada com a credencial guardada, refresh rotativo, modo offline com nova tentativa (15 s → 5 min), vínculo Google/Facebook, conflito de conta sem mesclar, troca de fazenda guardando a anterior |
| Provedores | `scripts/services/auth_providers.gd` | contrato do plugin Android `TerraBelaAuth` (Credential Manager / Facebook SDK); sem plugin aparecem "em breve" |
| Fotografia da fazenda | `scripts/services/farm_state.gd` | snapshot versionado (schema 1, migração explícita) e restauração |
| Save (autoload `GameSave`) | `scripts/services/game_save.gd` | save local a cada 20 s, ao pausar e ao fechar (temporário + renomear, backup), Cloud Save com `operation_id` estável e `base_revision`, conflito com escolha do jogador |
| Interface | `scripts/ui/settings/farm_settings_modal.gd`, `scripts/ui/account/account_prompt.gd` | seção **Conta** nas Configurações (visitante/vinculado, estado do save, botões Google/Facebook) e janela de escolha entre fazendas |
| Acesso aos serviços | `scripts/services/services.gd` | busca os autoloads em `/root` (os testes `-s` não conhecem os nomes globais) |
| Crescimento | `scripts/farming/crop_plant.gd` | `growth_offset` para a planta restaurada continuar de onde estava, inclusive com o jogo fechado |
| Início | `scripts/core/loading_screen.gd` | com o mundo montado, restaura o save e inicia a sessão |
| Textos | `localization/ui.csv` | 30 chaves `ACCOUNT_*` / `SAVE_*` em PT, ES e EN |
| Android | `export_presets.cfg` (fora do Git) | permissões `internet` e `access_network_state` ligadas (estavam desligadas: o app não acessaria a API) |

### O que o save guarda

Dinheiro e ouro, nível/XP, missão atual, mochila, ajudantes (graduação, pagamento parcial, material entregue), vacas compradas, pilhas de estoque (tomate, milho, abóbora), leite, cocho, balcão, dinheiro não recolhido e cada cova plantada (estado, tempo de crescimento, frutos restantes). Fica de fora o que é transitório: clientes na fila, objetos voando, posição dos personagens, árvores cortadas (rebrotam) e timers da ordenha.

Com o jogo fechado as plantas continuam crescendo (até 7 dias contados). O ciclo de semeadura SOW-CYCLE-004 é respeitado ao restaurar.

### Regras de conflito (nada é mesclado nem apagado)

- **Conta Google/Facebook já ligada a outra fazenda:** a janela mostra as duas; "Ficar nesta" não muda nada; "Entrar na outra" troca a sessão. A credencial e o save da fazenda anterior ficam no aparelho (`previous_accounts` e `user://save/farm.<player_id>.json`). É também o caminho de **recuperar a fazenda num aparelho novo**: entrar como visitante, tocar em Google e escolher "Entrar na outra".
- **Save da nuvem mudou em outro aparelho e este também avançou:** a janela mostra nível, dinheiro e data de cada lado. A versão descartada fica como cópia (`farm.cloud_rev_N.json` ou `farm.before_cloud.json`); o servidor ainda guarda as 10 revisões anteriores.
- **Nuvem avançou e este aparelho não:** baixa sozinho e recarrega a fazenda.
- **Banco do servidor recriado (revisão menor):** reenvia este aparelho.

### Decisão provisória de economia

O ouro sempre vem do servidor ao restaurar da nuvem. O **dinheiro (cash) segue o snapshot** até o MVP-04 ligar a carteira ao ledger do servidor (`POST /wallet/operations`); hoje o servidor ignora o saldo do snapshot e a carteira dele fica em 0. **Aceita pelo PO (Celso) em 30/11/2026**, válida até o MVP-04.

## Testes executados

`Godot --headless --path . -s tools/account_save_smoke.gd` (42 verificações; rodado 3 vezes, todas OK):

- local: snapshot de 825 bytes; 19 itens restaurados iguais (dinheiro, ouro, nível, mochila, ajudante, pilhas, balcão, dinheiro não recolhido, leite, cova crescendo no mesmo estágio, cova madura com 3 frutos, cova colhida aguardando, fase de colheita, missão sem progresso fantasma); hash de progresso estável depois do JSON; schema mais novo recusado; 1 h fora amadurece a cova; arquivo principal corrompido cai no backup.
- online (QA): visitante criado; reabre a mesma fazenda com a credencial guardada; revisão 1 enviada; reenvio sem mudança não cria revisão; revisão 2; outro aparelho grava a 3; conflito perguntado com os resumos certos; "manter este aparelho" grava a 4 e guarda a 3 como cópia; nuvem avança sem mudança local → baixa e recarrega; token falso do Google recusado (`provider_not_configured`) sem derrubar a sessão nem vincular.

Regressão: 28 smokes do projeto; 24 OK. Os 3 que falham (`hud_smoke`, `shop_smoke`, `farm003_smoke`) já falhavam antes desta entrega: são checagens da loja V1 (nó `FarmShopModal`). O `account_save_smoke` falhou nessa rodada por uma limpeza incompleta da pasta de teste, já corrigida; depois disso passou 3 vezes seguidas.

Jogo real (tela de carregamento → fazenda, headless, 45 s): criou o visitante no QA, gravou `user://save/farm.json` e enviou a revisão 1. Na segunda abertura, reaproveitou o mesmo jogador (nenhum visitante novo) e o mesmo save. Os testes (`-s`) não tocam a rede nem o save real (`Services.is_test_run()`).

## O que ainda falta para fechar o aceite

1. **Plugin Android `TerraBelaAuth`** (Credential Manager + Facebook SDK) — sem ele, Google/Facebook ficam "em breve". O lado Godot e o servidor já estão prontos e testados até o ponto do token.
2. **Credenciais**: `GOOGLE_CLIENT_IDS` e `FACEBOOK_APP_ID/SECRET` no `.env` e `terrabela/auth/google_server_client_id` no projeto.
3. **Teste em Android real** (fechar/reabrir, modo avião, aparelho novo). No celular, o QA responde em `http://192.168.15.8/TerraBelaFarm/api/v1` (rede Wi-Fi do PC); conferir se a build aceita HTTP sem TLS.
4. **Armazenamento em Keystore** do Android (hoje: arquivo cifrado na área privada do app).
