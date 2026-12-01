extends Node
class_name WalletSync
## TBF-MVP-04: a carteira do jogo vira projeção do ledger do servidor.
##
## - Cada ganho/gasto do jogo (Wallet.transaction) vira uma operação com
##   operation_id estável numa fila persistida no aparelho (funciona offline).
## - A fila é enviada em lotes para POST /wallet/operations. Repetir o envio
##   (rede caiu no meio) não duplica: o servidor responde a mesma operação.
##   Depois de enviada uma vez, a operação fica congelada (mesmo id = mesmo valor).
## - Operações vizinhas iguais se juntam (o pagamento de 1 em 1 na plataforma do
##   ajudante vira uma operação só), respeitando o teto por operação.
## - Saldo mostrado = saldo do servidor + o que ainda está na fila.
## - Ouro nunca é creditado pelo app (só compra verificada ou benefício do servidor).
## - Primeira vez com o MVP-04: o dinheiro que o jogador já tinha só no aparelho é
##   importado uma única vez como venda (dentro dos tetos da política).

signal synced(cash: int, gold: int)
## Operação recusada pelo servidor (fora da política, saldo insuficiente...).
signal rejected(operation: Dictionary, code: String)

## Origem no jogo -> motivo no ledger (lista da política em Remote Config).
const SOURCE_REASON := {
    &"money_stack": "sale_collected",
    &"mission": "mission_reward",
    &"helper": "helper_hired",
    &"helper_refund": "helper_hired",
    &"cow": "animal_purchased",
    &"cow_refund": "animal_purchased",
}
## Origens que nunca vão ao servidor (loja simulada de testes).
const LOCAL_ONLY: Array[StringName] = [&"store_simulation"]
## Teto por operação da política (economy.client_credit.cash.max_per_operation).
const MAX_PER_OPERATION := 5000
## Teto diário de créditos do app (usado para limitar a importação inicial).
const MAX_PER_DAY := 200000
const BATCH := 50
const FLUSH_SECONDS := 4.0
const STATE_FILE := "wallet_sync.json"

var wallet: Wallet
var session: SessionService
var save_dir := "user://save"
## {"player_id", "queue": [ops], "server": {"cash","gold","known"}, "legacy_done", "rejected": [...]}
var state: Dictionary = {}

var _flushing := false
var _refreshing := false
var _flush_left := FLUSH_SECONDS
var _persist_pending := false

func _ready() -> void:
    set_process(false)

## Liga à carteira do mundo atual. `p_session` pode ser null (só local).
func attach(p_wallet: Wallet, p_session: SessionService, p_save_dir: String) -> void:
    if wallet and wallet.transaction.is_connected(_on_transaction):
        wallet.transaction.disconnect(_on_transaction)
    wallet = p_wallet
    session = p_session
    save_dir = p_save_dir
    state = _read()
    for key in ["queue", "rejected"]:
        if not (state.get(key) is Array):
            state[key] = []
    if not (state.get("server") is Dictionary):
        state["server"] = {"cash": 0, "gold": 0, "known": false}
    wallet.transaction.connect(_on_transaction)
    set_process(true)

func detach() -> void:
    if wallet and wallet.transaction.is_connected(_on_transaction):
        wallet.transaction.disconnect(_on_transaction)
    _persist()
    wallet = null
    set_process(false)

func get_queue() -> Array:
    return state.get("queue", [])

func pending_amount(currency: StringName) -> int:
    var total := 0
    for op in get_queue():
        if StringName(op["currency"]) == currency:
            total += int(op["amount"])
    return total

func _process(delta: float) -> void:
    if _persist_pending:
        _persist()
    _flush_left -= delta
    if _flush_left <= 0.0:
        _flush_left = FLUSH_SECONDS
        if not get_queue().is_empty() and _online():
            flush()

func _online() -> bool:
    return session != null and session.is_online()

# --- Fila ---------------------------------------------------------------------

func _on_transaction(currency: StringName, amount: int, source: StringName) -> void:
    if wallet == null or wallet.correcting or amount == 0 or LOCAL_ONLY.has(source):
        return
    if currency == &"gold" and amount > 0:
        return
    var reason := String(SOURCE_REASON.get(source, "shop_purchase" if amount < 0 else ""))
    if reason == "":
        push_warning("WalletSync: crédito de origem %s não tem motivo no ledger; não enviado." % source)
        return
    enqueue(currency, amount, reason)

## Põe na fila (juntando com a anterior igual, se ela ainda não foi enviada).
func enqueue(currency: StringName, amount: int, reason: String, reference: String = "") -> void:
    var queue: Array = get_queue()
    if not queue.is_empty():
        var last: Dictionary = queue.back()
        if not bool(last.get("sent", false)) and StringName(last["currency"]) == currency and String(last["reason"]) == reason and String(last.get("reference", "")) == reference:
            var merged := int(last["amount"]) + amount
            if merged == 0:
                queue.pop_back()
                _persist_pending = true
                return
            # Teto por operação só vale para crédito; gasto vai inteiro (nunca cobrado pela metade).
            if signi(merged) == signi(int(last["amount"])) and (merged < 0 or merged <= MAX_PER_OPERATION):
                last["amount"] = merged
                _persist_pending = true
                return
    var left := amount
    while left != 0:
        var part := mini(left, MAX_PER_OPERATION) if left > 0 else left
        queue.append({
            "id": "w-" + Crypto.new().generate_random_bytes(12).hex_encode(),
            "currency": String(currency),
            "amount": part,
            "reason": reason,
            "reference": reference,
            "sent": false,
        })
        left -= part
    state["queue"] = queue
    _persist_pending = true

# --- Servidor -----------------------------------------------------------------

## Lê a carteira do servidor, faz a importação inicial (uma vez) e envia a fila.
func refresh() -> void:
    if _refreshing or not _online() or wallet == null:
        return
    _refreshing = true
    _check_player()
    var r := await session.authed(HTTPClient.METHOD_GET, "/wallet")
    if r["ok"]:
        _set_server(r["body"])
        if not bool(state.get("legacy_done", false)):
            await _import_legacy()
        reconcile_display()
    _refreshing = false
    if not get_queue().is_empty():
        await flush()

## Envia até BATCH operações. Seguro para repetir.
func flush() -> void:
    if _flushing or not _online() or wallet == null or get_queue().is_empty():
        return
    _flushing = true
    _check_player()
    var batch: Array = []
    var payload: Array = []
    for op in get_queue():
        if batch.size() >= BATCH:
            break
        op["sent"] = true
        batch.append(op)
        var item := {"operation_id": op["id"], "currency": op["currency"], "amount": int(op["amount"]), "reason": op["reason"]}
        if String(op.get("reference", "")) != "":
            item["reference"] = op["reference"]
        payload.append(item)
    _persist()
    var r := await session.authed(HTTPClient.METHOD_POST, "/wallet/operations", {"operations": payload})
    _flushing = false
    if r["network_error"] or wallet == null:
        return
    if not r["ok"]:
        push_warning("WalletSync: lote recusado (%s)." % String(r["code"]))
        return
    var done := {}
    for result in r["body"].get("results", []):
        var res := result as Dictionary
        var id := String(res.get("operation_id", ""))
        done[id] = true
        if String(res.get("status", "")) == "rejected":
            var code := String((res.get("error", {}) as Dictionary).get("code", "rejected"))
            var op := _find(id)
            var log: Array = state["rejected"]
            log.append({"op": op, "code": code, "at": Time.get_datetime_string_from_system(true)})
            while log.size() > 20:
                log.pop_front()
            push_warning("WalletSync: operação recusada (%s): %s" % [code, JSON.stringify(op)])
            rejected.emit(op, code)
    state["queue"] = get_queue().filter(func(op: Dictionary) -> bool: return not done.has(String(op["id"])))
    _set_server(r["body"].get("wallet", {}))
    reconcile_display()
    _persist()

## Saldo do jogo = servidor + fila (nunca negativo).
func reconcile_display() -> void:
    if wallet == null or not bool(state["server"].get("known", false)):
        return
    var cash := int(state["server"]["cash"]) + pending_amount(&"cash")
    var gold := int(state["server"]["gold"]) + pending_amount(&"gold")
    if cash != wallet.get_balance() or gold != wallet.get_gold():
        wallet.apply_server_balance(maxi(cash, 0), maxi(gold, 0))
    synced.emit(cash, gold)

func server_cash() -> int:
    return int(state["server"].get("cash", 0))

func server_gold() -> int:
    return int(state["server"].get("gold", 0))

func _set_server(w: Dictionary) -> void:
    if w.has("cash"):
        state["server"] = {"cash": int(w["cash"]), "gold": int(w.get("gold", 0)), "known": true}
        _persist_pending = true

## Dinheiro que existia só no aparelho antes do MVP-04: vira venda, uma vez, se o
## ledger do servidor ainda estiver vazio para este jogador.
func _import_legacy() -> void:
    var r := await session.authed(HTTPClient.METHOD_GET, "/wallet/ledger?limit=1")
    if not r["ok"]:
        return
    state["legacy_done"] = true
    if not (r["body"].get("items", []) as Array).is_empty():
        return
    var local_cash := wallet.get_balance() - pending_amount(&"cash") - server_cash()
    var amount := mini(local_cash, MAX_PER_DAY)
    if amount > 0:
        enqueue(&"cash", amount, "sale_collected", "legacy_import")
    _persist()

## A fila pertence a um jogador; se a sessão trocou de fazenda, começa outra.
func _check_player() -> void:
    if session == null or session.player_id == "":
        return
    var owner := String(state.get("player_id", ""))
    if owner == "":
        state["player_id"] = session.player_id
    elif owner != session.player_id:
        _write("%s/wallet_sync.%s.json" % [save_dir, owner], state)
        state = {"player_id": session.player_id, "queue": [], "server": {"cash": 0, "gold": 0, "known": false}, "legacy_done": true, "rejected": []}
        _persist_pending = true

func _find(id: String) -> Dictionary:
    for op in get_queue():
        if String(op["id"]) == id:
            return op
    return {"id": id}

# --- Arquivo ------------------------------------------------------------------

func _persist() -> void:
    _persist_pending = false
    _write(save_dir + "/" + STATE_FILE, state)

func _read() -> Dictionary:
    var path := save_dir + "/" + STATE_FILE
    if not FileAccess.file_exists(path):
        return {}
    var json := JSON.new()
    if json.parse(FileAccess.get_file_as_string(path)) != OK:
        push_warning("WalletSync: fila ilegível; começando vazia.")
        return {}
    return json.data if json.data is Dictionary else {}

func _write(path: String, data: Dictionary) -> void:
    DirAccess.make_dir_recursive_absolute(ProjectSettings.globalize_path(save_dir))
    var tmp := path + ".tmp"
    var file := FileAccess.open(tmp, FileAccess.WRITE)
    if file == null:
        push_error("WalletSync: não foi possível gravar %s" % path)
        return
    file.store_string(JSON.stringify(data))
    file.close()
    var dir := DirAccess.open(save_dir)
    if dir.rename(tmp.get_file(), path.get_file()) != OK:
        dir.remove(path.get_file())
        dir.rename(tmp.get_file(), path.get_file())
