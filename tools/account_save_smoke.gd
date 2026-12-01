extends SceneTree
## Testes headless do TBF-MVP-02 (sessão visitante, vínculo) e TBF-MVP-03 (save
## local + Cloud Save). Código de saída 1 em falha.
## Uso: Godot --headless --path . -s tools/account_save_smoke.gd [-- --api=URL]
##
## Parte local (sempre): fotografia da fazenda -> JSON -> mundo novo, crescimento
## com o jogo fechado, arquivo principal corrompido cai no backup.
## Parte online (se a API responder; padrão = QA local do XAMPP): visitante,
## reentrada com a credencial guardada, envio idempotente, conflito com outro
## aparelho (manter este / usar a nuvem) e vínculo recusado sem perder a sessão.
## Usa user://test_account_save, nunca o save real do jogo.

const TEST_DIR := "user://test_account_save"
const DEFAULT_API := "http://localhost/terrabelafarm_app/api/v1"

var _failures := 0
var _api := DEFAULT_API

func _initialize() -> void:
    for arg in OS.get_cmdline_user_args():
        if arg.begins_with("--api="):
            _api = arg.trim_prefix("--api=")
    call_deferred("_run")

func _check(condition: bool, message: String) -> void:
    if not condition:
        _failures += 1
        push_error("ACCOUNT_SAVE_SMOKE_FAIL: " + message)
    else:
        print("  ok  ", message)

func _run() -> void:
    _clean_dir()
    await _test_snapshot_roundtrip()
    await _test_offline_growth()
    await _test_local_files()
    var online := await _api_available()
    if online:
        await _test_online()
    else:
        print("ACCOUNT_SAVE_SMOKE: API %s fora do ar; parte online pulada." % _api)
    _clean_dir()
    if _failures > 0:
        print("ACCOUNT_SAVE_SMOKE_FAILED failures=", _failures)
        quit(1)
        return
    print("ACCOUNT_SAVE_SMOKE_OK online=", online)
    quit()

# --- auxiliares ------------------------------------------------------------------

func _new_world() -> FarmWorld:
    TranslationServer.set_locale("pt_BR")
    var world := (load("res://scenes/world/farm_world.tscn") as PackedScene).instantiate() as FarmWorld
    root.add_child(world)
    await process_frame
    world.set_process(false)
    world.harvest_controller.enabled = false
    world.sales_controller.set_process(false)
    world.customer_queue.set_process(false)
    world.farmer.global_position = Vector3(-20.0, 1.0, -20.0)
    return world

func _free(node: Node) -> void:
    if node and is_instance_valid(node):
        node.queue_free()
    await process_frame

func _wait(condition: Callable, seconds: float) -> bool:
    var waited := 0.0
    while not condition.call() and waited < seconds:
        await create_timer(0.1).timeout
        waited += 0.1
    return condition.call()

func _clean_dir(path: String = "") -> void:
    if path == "":
        path = ProjectSettings.globalize_path(TEST_DIR)
    var dir := DirAccess.open(path)
    if dir:
        for sub in dir.get_directories():
            _clean_dir(path.path_join(sub))
            dir.remove(sub)
        for file in dir.get_files():
            dir.remove(file)
    DirAccess.make_dir_recursive_absolute(ProjectSettings.globalize_path(TEST_DIR))

## Monta um progresso conhecido no mundo.
func _make_progress(world: FarmWorld) -> Dictionary:
    world.wallet.set_balance(1234)
    world.wallet.set_gold(7)
    world.player_level.from_dict({"level": 3, "xp": 25})
    world.harvest_inventory.set_amount(&"tomato", 12)
    world.helper_hiring.set_grade(1)
    world.tomato_pile.set_stored_total(16)
    world.sales_counter.set_stored_total(8)
    world.money_stack.set_balance(30)
    world.milk_station.pile.set_stored_total(5)
    var cells: Array = world.planting_grid.cells.keys()
    cells.sort()
    var growing: String = cells[0]
    var ripe: String = cells[1]
    var harvested: String = cells[2]
    world.spawn_crop_at_stage(growing, 1)
    world.spawn_crop_at_stage(ripe, CropPlant.STAGES.size() - 1)
    world.planting_grid.set_remaining_yield(ripe, 3)
    world.spawn_crop_at_stage(harvested, CropPlant.STAGES.size() - 1)
    world.planting_grid.begin_harvest(harvested)
    world.planting_grid.consume_yield(harvested, 999)
    world.planting_grid.finish_harvest(harvested)
    await process_frame
    world.mission_tracker.from_dict({"index": 1, "round": 0, "progress": 2, "completed": false})
    return {"growing": growing, "ripe": ripe, "harvested": harvested}

# --- parte local -----------------------------------------------------------------

func _test_snapshot_roundtrip() -> void:
    print("snapshot local:")
    var w1 := await _new_world()
    var ids := await _make_progress(w1)
    var snapshot := FarmState.capture(w1)
    var size := JSON.stringify(snapshot).length()
    _check(size < 262144, "snapshot cabe no limite da nuvem (%d bytes)" % size)
    var parsed: Dictionary = JSON.parse_string(JSON.stringify(snapshot))
    await _free(w1)
    var w2 := await _new_world()
    FarmState.apply(w2, FarmState.migrate(parsed), 0.0)
    await process_frame
    _check(w2.wallet.get_balance() == 1234, "dinheiro restaurado (%d)" % w2.wallet.get_balance())
    _check(w2.wallet.get_gold() == 7, "ouro restaurado")
    _check(w2.player_level.level == 3 and w2.player_level.xp == 25, "nível e XP restaurados")
    _check(w2.harvest_inventory.get_amount(&"tomato") == 12, "mochila restaurada")
    _check(w2.helper_hiring.grade == 1, "ajudante contratado restaurado")
    _check(w2.tomato_pile.get_stored_total() == 16, "pilha do tomate restaurada")
    _check(w2.sales_counter.get_stored_total() == 8, "balcão restaurado")
    _check(w2.money_stack.get_balance() == 30, "dinheiro não recolhido restaurado")
    _check(w2.milk_station.pile.get_stored_total() == 5, "leite restaurado")
    var grid := w2.planting_grid
    _check(grid.cells[ids["growing"]]["state"] == "SEEDED", "cova crescendo continua plantada")
    var crop := w2.crops.get(ids["growing"]) as CropPlant
    _check(crop != null and crop.stage_index == 1, "cova crescendo no mesmo estágio")
    _check(grid.cells[ids["ripe"]]["state"] == PlantingGrid.STATE_RIPE and grid.get_remaining_yield(ids["ripe"]) == 3, "cova madura com 3 frutos restantes")
    _check(grid.cells[ids["harvested"]]["state"] == PlantingGrid.STATE_HARVESTED, "cova colhida espera o fim da colheita")
    _check(w2.is_harvest_phase(grid), "cultivo segue em fase de colheita (SOW-CYCLE-004)")
    _check(w2.mission_tracker.index == 1 and w2.mission_tracker.progress == 2, "missão restaurada por último (sem progresso fantasma)")
    _check(GameSaveService.progress_hash(snapshot) == GameSaveService.progress_hash(parsed), "hash do progresso igual depois de passar pelo JSON")
    var again := FarmState.capture(w2)
    _check(GameSaveService.progress_hash(again) == GameSaveService.progress_hash(snapshot), "restaurar e salvar de novo não muda o progresso")
    await _free(w2)
    _check(FarmState.migrate({"schema_version": 99}).is_empty(), "schema mais novo que o app é recusado")

func _test_offline_growth() -> void:
    print("crescimento com o jogo fechado:")
    var w1 := await _new_world()
    var ids := await _make_progress(w1)
    var snapshot: Dictionary = JSON.parse_string(JSON.stringify(FarmState.capture(w1)))
    await _free(w1)
    var w2 := await _new_world()
    FarmState.apply(w2, snapshot, 3600.0)
    await process_frame
    _check(w2.planting_grid.cells[ids["growing"]]["state"] == PlantingGrid.STATE_RIPE, "1 h fora: a cova que crescia amadureceu")
    await _free(w2)

func _test_local_files() -> void:
    print("arquivos locais:")
    var saves := GameSaveService.new()
    saves.save_dir = TEST_DIR + "/local"
    saves.offline_only = true
    root.add_child(saves)
    var world := await _new_world()
    await _make_progress(world)
    saves.attach_world(world)
    _check(saves.status == "local_only", "sem sessão: modo só local")
    saves.save_local()
    world.wallet.set_balance(4321)
    saves.save_local()
    _check(FileAccess.file_exists(saves.MAIN_FILE) and FileAccess.file_exists(saves.BACKUP_FILE), "grava principal e backup")
    var read := saves.read_local()
    _check(read.get("source") == "local" and int(read["data"]["wallet"]["cash"]) == 4321, "lê o principal")
    var file := FileAccess.open(saves.MAIN_FILE, FileAccess.WRITE)
    file.store_string("{corrompido")
    file.close()
    read = saves.read_local()
    _check(read.get("source") == "backup" and int(read["data"]["wallet"]["cash"]) == 1234, "principal corrompido: usa o backup")
    await _free(world)
    await _free(saves)

# --- parte online ----------------------------------------------------------------

func _api_available() -> bool:
    var api := ApiClient.new()
    api.base_url = _api
    root.add_child(api)
    var r := await api.call_api(HTTPClient.METHOD_GET, "/health")
    api.queue_free()
    return bool(r.get("ok", false))

func _new_session(store_file: String) -> SessionService:
    var s := (load("res://scripts/services/session_service.gd") as GDScript).new() as SessionService
    root.add_child(s)
    s.api.base_url = _api
    s.store = SecureStore.new(TEST_DIR + "/" + store_file)
    return s

## TBF-MVP-04: carteira como projeção do ledger.
func _test_wallet(session: SessionService, world: FarmWorld, ws: WalletSync) -> void:
    print("carteira (MVP-04):")
    var hist := await session.authed(HTTPClient.METHOD_GET, "/wallet/ledger?limit=100")
    var items: Array = hist["body"].get("items", [])
    var legacy := items.filter(func(i: Dictionary) -> bool: return str(i.get("reference", "")) == "legacy_import")
    _check(legacy.size() == 1 and int(legacy[0]["amount"]) == 1234, "importação inicial aparece uma vez no ledger")
    var base := ws.server_cash()
    world.wallet.add(300, &"money_stack")
    await ws.flush()
    _check(ws.server_cash() == base + 300 and ws.get_queue().is_empty(), "coleta no balcão vira crédito sale_collected")
    world.wallet.add(20, &"mission")
    await ws.flush()
    hist = await session.authed(HTTPClient.METHOD_GET, "/wallet/ledger?limit=1")
    _check(ws.server_cash() == base + 320 and String(hist["body"]["items"][0]["reason"]) == "mission_reward", "recompensa de missão aceita (mission_reward)")
    for i in 100:
        world.wallet.spend(1, &"helper")
    _check(ws.get_queue().size() == 1 and int(ws.get_queue()[0]["amount"]) == -100, "100 pagamentos de 1 na plataforma viram 1 operação")
    await ws.flush()
    _check(ws.server_cash() == base + 220 and world.wallet.get_balance() == base + 220, "gasto do ajudante debitado no servidor")

    var op := {"operation_id": "w-replay-%d" % Time.get_ticks_msec(), "currency": "cash", "amount": 50, "reason": "sale_collected"}
    var first := await session.authed(HTTPClient.METHOD_POST, "/wallet/operations", {"operations": [op]})
    var again := await session.authed(HTTPClient.METHOD_POST, "/wallet/operations", {"operations": [op]})
    _check(first["ok"] and again["ok"] and bool(again["body"]["results"][0].get("replayed", false)), "mesma operação enviada de novo é reconhecida (replay)")
    _check(int(again["body"]["wallet"]["cash"]) == base + 270, "replay não duplica o saldo")
    await ws.refresh()
    _check(world.wallet.get_balance() == base + 270, "jogo alinhado ao servidor")

    var progress := world.mission_tracker.progress
    world.wallet.apply_server_balance(world.wallet.get_balance() + 999, world.wallet.get_gold())
    _check(world.mission_tracker.progress == progress and ws.get_queue().is_empty(), "correção do servidor não conta como missão nem vira operação")
    ws.reconcile_display()
    _check(world.wallet.get_balance() == base + 270, "correção volta ao saldo do servidor")

    world.wallet.add_gold(10, &"mission")
    _check(ws.get_queue().is_empty(), "ouro nunca é creditado pelo app")
    ws.reconcile_display()
    _check(world.wallet.get_gold() == ws.server_gold(), "ouro sempre igual ao do servidor")

    ws.enqueue(&"cash", -999999, "shop_purchase")
    var refused := []
    ws.rejected.connect(func(_o: Dictionary, code: String) -> void: refused.append(code), CONNECT_ONE_SHOT)
    await ws.flush()
    _check(refused.size() == 1 and ws.get_queue().is_empty() and world.wallet.get_balance() == base + 270, "gasto acima do saldo recusado (%s) sem mexer no saldo [fila %d, saldo %d, esperado %d]" % [str(refused), ws.get_queue().size(), world.wallet.get_balance(), base + 270])

    ws.session = null
    world.wallet.add(40, &"money_stack")
    ws._persist()
    var reread := WalletSync.new()
    root.add_child(reread)
    var probe := Wallet.new()
    root.add_child(probe)
    reread.attach(probe, null, ws.save_dir)
    _check(reread.get_queue().size() == 1 and int(reread.get_queue()[0]["amount"]) == 40, "offline: a fila fica gravada no aparelho %s" % JSON.stringify(reread.get_queue()))
    reread.detach()
    await _free(reread)
    await _free(probe)
    ws.session = session
    await ws.flush()
    _check(ws.server_cash() == base + 310 and ws.get_queue().is_empty(), "de volta online: a fila é enviada")

func _test_online() -> void:
    print("online (%s):" % _api)
    var s1 := _new_session("account1.dat")
    s1.start()
    _check(await _wait(func() -> bool: return s1.is_online(), 15.0), "visitante criado sem cadastro")
    var player := s1.player_id
    _check(player.length() == 36, "player_id recebido")
    _check(s1.is_guest_only(), "conta começa como visitante")
    await _free(s1)

    var s2 := _new_session("account1.dat")
    s2.start()
    _check(await _wait(func() -> bool: return s2.is_online(), 15.0) and s2.player_id == player, "reabre a mesma fazenda com a credencial guardada")

    var saves := GameSaveService.new()
    saves.save_dir = TEST_DIR + "/device_a"
    saves.session = s2
    var reloads := [0]
    saves.reload_handler = func() -> void: reloads[0] += 1
    root.add_child(saves)
    var world := await _new_world()
    await _make_progress(world)
    saves.attach_world(world)
    _check(await _wait(func() -> bool: return saves.status == "synced", 15.0), "primeiro envio para a nuvem")
    var ws := saves.wallet_sync
    _check(ws.server_cash() == 1234 and world.wallet.get_balance() == 1234, "MVP-04: dinheiro que só existia no aparelho importado uma vez para o ledger (%d)" % ws.server_cash())
    var cloud := await s2.authed(HTTPClient.METHOD_GET, "/save")
    var rev := int(cloud["body"].get("revision", 0))
    _check(rev == 1 and int(cloud["body"]["snapshot"]["wallet"]["cash"]) == 1234, "nuvem com a revisão 1 e o progresso")

    saves.sync_now()
    await create_timer(1.0).timeout
    cloud = await s2.authed(HTTPClient.METHOD_GET, "/save")
    _check(int(cloud["body"]["revision"]) == 1, "sem mudança de progresso, nada é reenviado")

    world.wallet.add(766, &"money_stack")
    await ws.flush()
    saves.sync_now()
    _check(await _wait(func() -> bool: return saves.status == "synced", 10.0), "progresso novo enviado")
    cloud = await s2.authed(HTTPClient.METHOD_GET, "/save")
    _check(int(cloud["body"]["revision"]) == 2, "revisão 2 na nuvem")

    # Outro aparelho grava por cima (base = revisão atual).
    var other: Dictionary = (cloud["body"]["snapshot"] as Dictionary).duplicate(true)
    other["wallet"]["cash"] = 9999
    var posted := await s2.authed(HTTPClient.METHOD_POST, "/sync", {"operation_id": "test-other-%d" % Time.get_ticks_msec(), "base_revision": 2, "schema_version": 1, "snapshot": other})
    _check(posted["ok"], "outro aparelho gravou a revisão 3")
    var conflicts := []
    saves.cloud_conflict.connect(func(local: Dictionary, remote: Dictionary) -> void: conflicts.append([local, remote]))
    world.wallet.add(500, &"money_stack")
    saves.save_local()
    saves.reconcile()
    _check(await _wait(func() -> bool: return conflicts.size() == 1, 10.0), "os dois avançaram: pergunta ao jogador")
    if conflicts.size() == 1:
        _check(int(conflicts[0][0]["cash"]) == 2500 and int(conflicts[0][1]["cash"]) == 9999, "resumos mostram este aparelho e a nuvem")
    saves.resolve_cloud_conflict(false)
    _check(await _wait(func() -> bool: return saves.status == "synced", 10.0), "manter este aparelho: envia por cima")
    cloud = await s2.authed(HTTPClient.METHOD_GET, "/save")
    _check(int(cloud["body"]["revision"]) == 4 and int(cloud["body"]["snapshot"]["wallet"]["cash"]) == 2500, "nuvem com o progresso deste aparelho")
    _check(FileAccess.file_exists(saves.save_dir + "/farm.cloud_rev_3.json"), "versão descartada da nuvem guardada como cópia")

    # Outro aparelho avança e este não mudou nada: baixa sozinho. O dinheiro do
    # snapshot de outro aparelho (7777) é ignorado: vale o ledger do servidor.
    other["wallet"]["cash"] = 7777
    posted = await s2.authed(HTTPClient.METHOD_POST, "/sync", {"operation_id": "test-other2-%d" % Time.get_ticks_msec(), "base_revision": 4, "schema_version": 1, "snapshot": other})
    saves.reconcile()
    _check(await _wait(func() -> bool: return reloads[0] == 1, 10.0), "sem progresso local novo: usa a nuvem e recarrega")
    var local := saves.read_local()
    _check(int(local["data"]["wallet"]["cash"]) == ws.server_cash() and ws.server_cash() == 2500, "MVP-04: fazenda da nuvem com o saldo do servidor, não o do snapshot (%d)" % int(local["data"]["wallet"]["cash"]))

    await _test_wallet(s2, world, ws)

    # Vínculo com token falso: recusado pelo servidor, sessão continua.
    s2.providers.test_override = func(_p: String) -> Dictionary: return {"ok": true, "payload": {"id_token": "eyJhbGciOiJSUzI1NiJ9.e30.ZmFrZS1zaWduYXR1cmU"}}
    var link := await s2.link_provider("google")
    _check(not link["ok"] and String(link["code"]) in ["invalid_provider_token", "provider_not_configured", "service_unavailable"], "token falso do Google recusado (%s)" % String(link["code"]))
    _check(s2.is_online() and s2.player_id == player and s2.is_guest_only(), "recusa não derruba a sessão nem vincula")
    await _free(world)
    await _free(saves)
    await _free(s2)
