extends Node
class_name GameSaveService
## Autoload "GameSave" (TBF-MVP-03): save local versionado + Cloud Save.
##
## Local: user://save/farm.json, escrito num temporário e renomeado; a versão
## anterior vira farm.bak.json (usada se a principal estiver corrompida).
## Grava a cada AUTOSAVE_SECONDS, ao ir para segundo plano e ao fechar.
##
## Nuvem: POST /sync com operation_id estável (repetir não duplica) e
## base_revision (não sobrescreve outro aparelho às cegas). Divergência entre
## este aparelho e a nuvem -> sinal cloud_conflict; o jogador escolhe. Nada é
## apagado: a versão descartada fica em user://save/ como arquivo de backup.
## Dinheiro e ouro vêm do ledger do servidor (TBF-MVP-04, WalletSync): o saldo do
## snapshot só serve para mostrar algo enquanto o jogo está offline.

signal status_changed(status: String)
## O save da nuvem mudou em outro aparelho e este também tem progresso novo.
## Resumos: {"level", "cash", "saved_at_unix"}.
signal cloud_conflict(local_summary: Dictionary, cloud_summary: Dictionary)

const DEFAULT_DIR := "user://save"
const LOADING_SCENE := "res://scenes/core/loading_screen.tscn"
const AUTOSAVE_SECONDS := 20.0
const DEFAULT_SYNC_SECONDS := 120.0

## local_only | syncing | synced | pending | offline | conflict | error
var status := "local_only"
var world: FarmWorld
## De onde veio a fazenda desta sessão: "new", "local", "backup", "cloud".
var restored_from := "new"
var sync_interval := DEFAULT_SYNC_SECONDS

## Pasta dos arquivos (os testes usam outra para não tocar o save real).
var save_dir := DEFAULT_DIR
var MAIN_FILE: String:
    get: return save_dir + "/farm.json"
var BACKUP_FILE: String:
    get: return save_dir + "/farm.bak.json"
var META_FILE: String:
    get: return save_dir + "/sync.json"
var DIR: String:
    get: return save_dir

## Testes: substitui a recarga da cena depois de trocar pela fazenda da nuvem.
var reload_handler: Callable = Callable()

## TBF-MVP-04: fila de ganhos/gastos para o ledger do servidor.
var wallet_sync: WalletSync

var _meta: Dictionary = {}
var _autosave_left := AUTOSAVE_SECONDS
var _sync_left := 5.0
var _syncing := false
var _reconciling := false
var _pending_cloud: Dictionary = {}
var _signals_connected := false

## Sessão do backend: o autoload Session ou outra instância injetada (testes).
var session: SessionService
## true = só save local, sem nuvem (testes).
var offline_only := false

func _ready() -> void:
    set_process(false)

func _online() -> bool:
    return _session() != null and _session().is_online()

func _session() -> SessionService:
    if offline_only:
        return null
    if session == null:
        session = Services.session()
    return session

## Chamado pela tela de carregamento com o mundo já montado (antes do 1º quadro).
func attach_world(p_world: FarmWorld) -> void:
    world = p_world
    _pending_cloud = {}
    _meta = _read_json(META_FILE)
    restored_from = "new"
    var loaded := read_local()
    if not loaded.is_empty():
        var data: Dictionary = loaded["data"]
        FarmState.apply(world, data, _offline_seconds(data))
        restored_from = loaded["source"]
    _autosave_left = AUTOSAVE_SECONDS
    _sync_left = 5.0
    if wallet_sync == null:
        wallet_sync = WalletSync.new()
        wallet_sync.name = "WalletSync"
        add_child(wallet_sync)
    wallet_sync.attach(world.wallet, _session(), save_dir)
    set_process(true)
    world.tree_exiting.connect(_on_world_exiting, CONNECT_ONE_SHOT)
    if _session() == null:
        _set_status("local_only")
        return
    if not _signals_connected:
        _signals_connected = true
        _session().state_changed.connect(_on_session_state)
        _session().player_changed.connect(func(_id: String) -> void: reconcile())
    _session().start()
    if _online():
        reconcile()
    else:
        _set_status("local_only" if _meta.get("player_id", "") == "" else "offline")

func _on_world_exiting() -> void:
    if wallet_sync:
        wallet_sync.detach()
    if world:
        save_local()
    world = null
    set_process(false)

func _process(delta: float) -> void:
    if world == null:
        return
    _autosave_left -= delta
    if _autosave_left <= 0.0:
        _autosave_left = AUTOSAVE_SECONDS
        save_local()
    _sync_left -= delta
    if _sync_left <= 0.0:
        _sync_left = sync_interval
        if bool(_meta.get("dirty", false)) and _online():
            sync_now()

func _notification(what: int) -> void:
    if what in [NOTIFICATION_APPLICATION_PAUSED, NOTIFICATION_APPLICATION_FOCUS_OUT, NOTIFICATION_WM_CLOSE_REQUEST]:
        if world:
            save_local()
            if wallet_sync:
                wallet_sync._persist()
            if _online():
                sync_now()
                if wallet_sync:
                    wallet_sync.flush()

# --- Local ---------------------------------------------------------------------

## Lê o save local (principal ou backup), já migrado. {} se não houver.
func read_local() -> Dictionary:
    for pair in [[MAIN_FILE, "local"], [BACKUP_FILE, "backup"]]:
        var raw := _read_json(pair[0])
        if raw.is_empty():
            continue
        var data := FarmState.migrate(raw)
        if data.is_empty():
            push_warning("GameSave: %s tem schema %s desconhecido; ignorado." % [pair[0], str(raw.get("schema_version"))])
            continue
        return {"data": data, "source": pair[1]}
    return {}

## Grava a fotografia atual. Marca "dirty" quando o progresso mudou desde o
## último envio para a nuvem. Retorna o snapshot gravado.
func save_local() -> Dictionary:
    if world == null or not is_instance_valid(world):
        return {}
    var snapshot := FarmState.capture(world)
    var digest := progress_hash(snapshot)
    if digest != String(_meta.get("synced_hash", "")):
        _meta["dirty"] = true
    _meta["local_hash"] = digest
    if FileAccess.file_exists(MAIN_FILE):
        _copy(MAIN_FILE, BACKUP_FILE)
    _write_json(MAIN_FILE, snapshot)
    _write_json(META_FILE, _meta)
    if bool(_meta.get("dirty", false)) and status == "synced":
        _set_status("pending")
    return snapshot

## Hash do progresso (sem horário do save nem tempo de crescimento, que mudam
## sozinhos): só muda quando o jogador realmente avançou.
static func progress_hash(snapshot: Dictionary) -> String:
    var copy := snapshot.duplicate(true)
    copy.erase("saved_at_unix")
    for crop in copy.get("fields", {}):
        for cell_id in copy["fields"][crop]:
            (copy["fields"][crop][cell_id] as Dictionary).erase("e")
    return JSON.stringify(_normalize(copy), "", true).sha256_text()

## JSON lido do disco/nuvem traz inteiros como float (5.0): normaliza para o
## hash não mudar só por ter passado pelo arquivo.
static func _normalize(value: Variant) -> Variant:
    if value is Dictionary:
        var out := {}
        for key in value:
            out[String(key)] = _normalize(value[key])
        return out
    if value is Array:
        var list := []
        for item in value:
            list.append(_normalize(item))
        return list
    if value is float and is_equal_approx(value, roundf(value)) and absf(value) < 9.0e15:
        return int(value)
    return value

func _offline_seconds(data: Dictionary) -> float:
    var saved := int(data.get("saved_at_unix", 0))
    if saved <= 0:
        return 0.0
    return maxf(0.0, Time.get_unix_time_from_system() - float(saved))

# --- Nuvem ---------------------------------------------------------------------

func _on_session_state(state: int) -> void:
    if state == SessionService.State.ONLINE:
        reconcile()
    elif state == SessionService.State.OFFLINE and world:
        _set_status("offline")

## Compara este aparelho com a nuvem e decide: enviar, baixar ou perguntar.
func reconcile() -> void:
    if _reconciling or world == null or not _online():
        return
    _reconciling = true
    # Carteira primeiro: importa o dinheiro antigo (uma vez) e alinha o saldo ao servidor.
    if wallet_sync:
        await wallet_sync.refresh()
    if world == null:
        _reconciling = false
        return
    var r := await _session().authed(HTTPClient.METHOD_GET, "/save")
    _reconciling = false
    if not r["ok"] or world == null:
        _set_status("offline" if r["network_error"] else "error")
        return
    var body: Dictionary = r["body"]
    var cloud_rev := int(body.get("revision", 0))
    var cloud: Variant = body.get("snapshot")
    var cloud_data: Dictionary = FarmState.migrate(cloud) if cloud is Dictionary else {}
    var server_wallet: Dictionary = body.get("wallet", {})
    var known_player := String(_meta.get("player_id", ""))
    var base := int(_meta.get("cloud_revision", 0))
    var dirty := bool(_meta.get("dirty", true))

    if known_player != "" and known_player != _session().player_id:
        # Trocou de fazenda (entrou com Google/Facebook em outra conta): o save
        # local da fazenda anterior fica guardado com o id dela.
        _copy(MAIN_FILE, "%s/farm.%s.json" % [DIR, known_player])
        _meta = {"player_id": _session().player_id, "cloud_revision": cloud_rev, "dirty": true}
        if not cloud_data.is_empty():
            _use_cloud(cloud_data, cloud_rev, server_wallet)
            return
        _write_json(META_FILE, _meta)
        sync_now()
        return

    if known_player == "":
        _meta["player_id"] = _session().player_id
        _meta["cloud_revision"] = cloud_rev
        if not cloud_data.is_empty() and restored_from == "new":
            _use_cloud(cloud_data, cloud_rev, server_wallet)
            return
        _meta["dirty"] = true
        _write_json(META_FILE, _meta)
        sync_now()
        return

    if cloud_rev < base:
        # Servidor perdeu revisões (ex.: banco de QA recriado): reenvia este aparelho.
        _meta["cloud_revision"] = cloud_rev
        _meta["dirty"] = true
        _write_json(META_FILE, _meta)
        sync_now()
        return
    if cloud_rev == base:
        if dirty:
            sync_now()
        else:
            _set_status("synced")
        return
    # A nuvem avançou em outro aparelho.
    if cloud_data.is_empty():
        _meta["cloud_revision"] = cloud_rev
        sync_now()
        return
    save_local()
    if not bool(_meta.get("dirty", false)):
        _use_cloud(cloud_data, cloud_rev, server_wallet)
        return
    _pending_cloud = {"data": cloud_data, "revision": cloud_rev, "wallet": server_wallet}
    _set_status("conflict")
    cloud_conflict.emit(summary(FarmState.capture(world)), summary(cloud_data))

## Escolha do jogador no conflito de save.
func resolve_cloud_conflict(use_cloud: bool) -> void:
    if _pending_cloud.is_empty():
        return
    var pending := _pending_cloud
    _pending_cloud = {}
    if use_cloud:
        _use_cloud(pending["data"], int(pending["revision"]), pending.get("wallet", {}))
        return
    # Mantém este aparelho: guarda a versão da nuvem e envia por cima dela.
    _write_json("%s/farm.cloud_rev_%d.json" % [DIR, int(pending["revision"])], pending["data"])
    _meta["cloud_revision"] = int(pending["revision"])
    _meta["dirty"] = true
    _write_json(META_FILE, _meta)
    sync_now()

func has_pending_conflict() -> bool:
    return not _pending_cloud.is_empty()

## Envia o save atual. Mesmo conteúdo = mesmo operation_id (repetição segura).
func sync_now() -> void:
    if _syncing or world == null or not _online():
        return
    _syncing = true
    var snapshot := save_local()
    var digest := String(_meta.get("local_hash", ""))
    if not bool(_meta.get("dirty", false)):
        _syncing = false
        _set_status("synced")
        return
    var pending: Dictionary = _meta.get("pending_op", {})
    if String(pending.get("hash", "")) != digest or int(pending.get("base", -1)) != int(_meta.get("cloud_revision", 0)):
        pending = {"id": "sync-" + Crypto.new().generate_random_bytes(12).hex_encode(), "hash": digest, "base": int(_meta.get("cloud_revision", 0)), "snapshot": snapshot}
        _meta["pending_op"] = pending
        _write_json(META_FILE, _meta)
    _set_status("syncing")
    var r := await _session().authed(HTTPClient.METHOD_POST, "/sync", {
        "operation_id": pending["id"],
        "base_revision": int(pending["base"]),
        "schema_version": FarmState.SCHEMA_VERSION,
        "snapshot": pending["snapshot"],
        "client_saved_at": Time.get_datetime_string_from_unix_time(int((pending["snapshot"] as Dictionary).get("saved_at_unix", 0))) + "Z",
    })
    _syncing = false
    if r["ok"]:
        _meta["cloud_revision"] = int(r["body"].get("revision", pending["base"]))
        _meta["synced_hash"] = String(pending["hash"])
        _meta["dirty"] = String(_meta.get("local_hash", "")) != String(pending["hash"])
        _meta.erase("pending_op")
        _write_json(META_FILE, _meta)
        _set_status("pending" if _meta["dirty"] else "synced")
        return
    if r["network_error"]:
        _set_status("offline")
    elif r["code"] == "save_conflict":
        _meta.erase("pending_op")
        reconcile()
    elif r["code"] == "idempotency_mismatch":
        _meta.erase("pending_op")
        _write_json(META_FILE, _meta)
        _set_status("pending")
    else:
        push_warning("GameSave: sync recusado (%s)." % String(r["code"]))
        _set_status("error")

## Troca a fazenda desta sessão pela da nuvem e recarrega o jogo.
func _use_cloud(data: Dictionary, revision: int, server_wallet: Dictionary) -> void:
    if FileAccess.file_exists(MAIN_FILE):
        _copy(MAIN_FILE, "%s/farm.before_cloud.json" % DIR)
    var copy := data.duplicate(true)
    var wallet: Dictionary = copy.get("wallet", {})
    # MVP-04: o saldo é sempre o do servidor (+ o que ainda está na fila deste aparelho).
    var pending_cash: int = wallet_sync.pending_amount(&"cash") if wallet_sync else 0
    var pending_gold: int = wallet_sync.pending_amount(&"gold") if wallet_sync else 0
    if server_wallet.has("cash"):
        wallet["cash"] = maxi(0, int(server_wallet["cash"]) + pending_cash)
        wallet["gold"] = maxi(0, int(server_wallet.get("gold", 0)) + pending_gold)
    copy["wallet"] = wallet
    _write_json(MAIN_FILE, copy)
    _meta["player_id"] = _session().player_id
    _meta["cloud_revision"] = revision
    _meta["synced_hash"] = progress_hash(copy)
    _meta["local_hash"] = _meta["synced_hash"]
    _meta["dirty"] = false
    _meta.erase("pending_op")
    _write_json(META_FILE, _meta)
    _set_status("synced")
    _reload_game()

func _reload_game() -> void:
    if reload_handler.is_valid():
        reload_handler.call()
        return
    var old := world
    world = null
    set_process(false)
    if old and is_instance_valid(old):
        if old.tree_exiting.is_connected(_on_world_exiting):
            old.tree_exiting.disconnect(_on_world_exiting)
        old.queue_free()
    get_tree().change_scene_to_file(LOADING_SCENE)

static func summary(data: Dictionary) -> Dictionary:
    return {
        "level": int((data.get("level", {}) as Dictionary).get("level", 1)),
        "cash": int((data.get("wallet", {}) as Dictionary).get("cash", 0)),
        "saved_at_unix": int(data.get("saved_at_unix", 0)),
    }

func _set_status(value: String) -> void:
    if status == value:
        return
    status = value
    status_changed.emit(status)

# --- Arquivos ------------------------------------------------------------------

func _read_json(path: String) -> Dictionary:
    if not FileAccess.file_exists(path):
        return {}
    var json := JSON.new()
    if json.parse(FileAccess.get_file_as_string(path)) != OK:
        push_warning("GameSave: %s ilegível (%s)." % [path, json.get_error_message()])
        return {}
    return json.data if json.data is Dictionary else {}

func _write_json(path: String, data: Dictionary) -> bool:
    DirAccess.make_dir_recursive_absolute(ProjectSettings.globalize_path(DIR))
    var tmp := path + ".tmp"
    var file := FileAccess.open(tmp, FileAccess.WRITE)
    if file == null:
        push_error("GameSave: não foi possível gravar %s" % path)
        return false
    file.store_string(JSON.stringify(data))
    file.close()
    var dir := DirAccess.open(DIR)
    if dir.rename(tmp.get_file(), path.get_file()) != OK:
        dir.remove(path.get_file())
        if dir.rename(tmp.get_file(), path.get_file()) != OK:
            push_error("GameSave: falha ao substituir %s" % path)
            return false
    return true

func _copy(from: String, to: String) -> void:
    if FileAccess.file_exists(from):
        DirAccess.make_dir_recursive_absolute(ProjectSettings.globalize_path(DIR))
        DirAccess.copy_absolute(ProjectSettings.globalize_path(from), ProjectSettings.globalize_path(to))
