# TBF-MVP-04 — carteira do jogo como projeção do ledger do servidor

**Data:** 30/11/2026 · **Pedido:** Celso ("implemente o mvp 4")
**Ambiente de teste:** QA local `http://localhost/TerraBelaFarm` (XAMPP, MariaDB 10.4), Godot 4.7.2 headless.

## O que entrou

| Peça | Arquivo | Função |
| --- | --- | --- |
| Fila de operações | `scripts/services/wallet_sync.gd` (`WalletSync`) | ganhos/gastos viram operações com id estável, fila gravada em `user://save/wallet_sync.json`, envio em lote, replay seguro, junção de pagamentos de 1 em 1, saldo = servidor + fila, importação única do saldo antigo |
| Carteira | `scripts/economy/wallet.gd` | sinal `transaction(currency, amount, source)` em cada ganho/gasto; `apply_server_balance()` para alinhar ao servidor sem contar como ganho |
| Missões | `scripts/progression/mission_tracker.gd` | correção do servidor não conta como "recolher dinheiro" |
| Contratações | `scripts/helpers/helper_hiring.gd`, `scripts/world/farm_world.gd` | origem do gasto por plataforma (`helper` / `cow`) |
| Save | `scripts/services/game_save.gd` | carteira sincronizada antes do save; fazenda da nuvem com o saldo do servidor (fim da regra provisória) |
| Servidor | `backend/database/migrations/007_economy_mission_reward.sql`, `backend/config/remote-config.default.json` | `mission_reward` como crédito permitido (nova versão do Remote Config em cada ambiente) |
| Política | `docs/ECONOMY_POLICY.md` | seção "Carteira do app = ledger do servidor" |

Inventário: continua no save (decisão do backend: não há `player_inventory`); a regra de coleta (dinheiro só entra no saldo ao recolher) e o limite de 7 caixas na mochila não mudaram.

## Aceite: "replay e concorrência não duplicam saldo; preserva coleta e sete caixas"

`Godot --headless --path . -s tools/account_save_smoke.gd` — 57 verificações OK contra o QA, entre elas:

- dinheiro antigo importado uma vez (1.234, referência `legacy_import`);
- coleta no balcão → `sale_collected`; recompensa de missão → `mission_reward` aceita;
- 100 pagamentos de 1 na plataforma do ajudante → 1 operação de −100;
- mesma operação enviada duas vezes → `replayed`, saldo sem duplicar;
- correção do servidor não move missão nem gera operação;
- ouro nunca creditado pelo app; gasto acima do saldo recusado (`insufficient_funds`) sem mexer no saldo;
- fila sobrevive a reinício offline e é enviada ao voltar;
- fazenda restaurada da nuvem usa o saldo do servidor (2.500), não o do snapshot (7.777).

Concorrência no servidor: testes do backend (`php tests/run.php`) — corridas de vários processos no mesmo ledger e mesma chave não duplicam; 345 verificações OK. As 30 falhas restantes são do ambiente Windows (cron pelo shell, credenciais Google/Facebook/Play, banco de restauração) e já existiam.

Regressão do jogo: `helper`, `dairy`, `sales_counter`, `farm`, `crop_areas`, `loading_screen`, `customer`, `corn`, `pumpkin` — todos OK.

QA: a migration 007 foi aplicada sozinha na publicação local (backup `tbf-20261130-230221-f69506.sql.gz`).

## Pendências

- Teste em Android real (sem rede, rede caindo no meio do envio, dois aparelhos).
- Produção: publicar a migration 007 (aplica sozinha) — ver lista de arquivos na entrega.
- `mission_reward` e os valores de recompensa entram na revisão de balanceamento (MVP-11).
