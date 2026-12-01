extends RefCounted
class_name FarmState
## TBF-MVP-03: "fotografia" do progresso da fazenda (snapshot do save local e
## do Cloud Save) e a restauração dela num FarmWorld recém-montado.
##
## Entra: dinheiro e ouro, nível/XP, missão, mochila, ajudantes (graduação,
## pagamento parcial, material entregue), vacas compradas, pilhas de estoque,
## leite, cocho, balcão, dinheiro ainda não recolhido e cada cova plantada
## (estado, tempo de crescimento e frutos restantes).
## Não entra (transitório, recomeça ao abrir): clientes na fila, caixas/frutos
## voando, posição do fazendeiro e dos ajudantes, árvores cortadas (rebrotam)
## e timers de ordenha. A árvore visual nunca é serializada.

const SCHEMA_VERSION := 1
## Crescimento com o jogo fechado: no máximo 7 dias (relógio do aparelho pode
## ser adiantado; o ganho fica limitado ao ciclo das plantas).
const MAX_OFFLINE_SECONDS := 7.0 * 24.0 * 3600.0
const HARVESTING := "HARVESTING"

static func capture(world: FarmWorld) -> Dictionary:
    var data := {
        "schema_version": SCHEMA_VERSION,
        "saved_at_unix": int(Time.get_unix_time_from_system()),
        "app_version": ApiClient.app_version(),
        "wallet": {"cash": world.wallet.get_balance(), "gold": world.wallet.get_gold()},
        "level": world.player_level.to_dict(),
        "mission": world.mission_tracker.to_dict(),
        "inventory": world.harvest_inventory.to_dict(),
        "hirings": {},
        "piles": {},
        "counter": {},
        "money_stack": world.money_stack.get_balance(),
        "fields": {},
    }
    var hirings: Dictionary = data["hirings"]
    hirings["tomato"] = world.helper_hiring.to_dict()
    hirings["cows"] = world.cow_shop.to_dict()
    var piles: Dictionary = data["piles"]
    piles["tomato"] = world.tomato_pile.get_stored_total()
    piles["milk"] = world.milk_station.pile.get_stored_total()
    piles["feed"] = world.feed_trough.pile.get_stored_total()
    for entry in world.crop_areas:
        var crop := String(entry["crop"])
        if entry.has("hiring"):
            hirings[crop] = (entry["hiring"] as HelperHiring).to_dict()
        if entry.has("pile"):
            piles[crop] = (entry["pile"] as TomatoPile).get_stored_total()
    var counter: Dictionary = data["counter"]
    counter[String(world.sales_counter.item_id)] = world.sales_counter.get_stored_total()
    for item in world.sales_counter.get_stocked_items():
        counter[String(item)] = world.sales_counter.get_item_total(item)
    var fields: Dictionary = data["fields"]
    fields["tomato"] = _capture_grid(world, world.planting_grid)
    for crop in world.crop_grids:
        fields[String(crop)] = _capture_grid(world, world.crop_grids[crop])
    return data

static func _capture_grid(world: FarmWorld, grid: PlantingGrid) -> Dictionary:
    var cells := {}
    var now := Time.get_ticks_msec() / 1000.0
    for cell in grid.cells.values():
        var state := String(cell["state"])
        if state == "EMPTY":
            continue
        var entry := {"s": PlantingGrid.STATE_RIPE if state == HARVESTING else state, "y": int(cell["remaining_yield"])}
        var crop := world.crops.get(cell["id"]) as CropPlant
        if crop and is_instance_valid(crop):
            entry["e"] = snappedf(maxf(crop.get_growth_elapsed(), crop.elapsed_for_stage(crop.stage_index)), 0.1)
        elif float(cell["planted_at"]) > 0.0:
            entry["e"] = snappedf(maxf(0.0, now - float(cell["planted_at"])), 0.1)
        cells[String(cell["id"])] = entry
    return cells

## Migra snapshots antigos até SCHEMA_VERSION. Retorna {} se o formato for
## desconhecido ou mais novo que este app (o arquivo não é sobrescrito).
static func migrate(data: Dictionary) -> Dictionary:
    var version := int(data.get("schema_version", 0))
    if version < 1 or version > SCHEMA_VERSION:
        return {}
    # Próximas versões: if version == 1: ...; version = 2
    return data

## Aplica o snapshot num mundo recém-montado (antes do primeiro quadro de jogo).
## `offline_seconds`: tempo real desde o save (crescimento com o jogo fechado).
static func apply(world: FarmWorld, data: Dictionary, offline_seconds: float = 0.0) -> void:
    var offline := clampf(offline_seconds, 0.0, MAX_OFFLINE_SECONDS)
    # Ordem importa: a missão "recolher dinheiro/colher" reage aos sinais da
    # carteira e da mochila, então ela é restaurada por último.
    var wallet: Dictionary = data.get("wallet", {})
    world.wallet.set_balance(int(wallet.get("cash", 0)))
    world.wallet.set_gold(int(wallet.get("gold", 0)))
    world.player_level.from_dict(data.get("level", {}))
    world.harvest_inventory.from_dict(data.get("inventory", {}))

    var hirings: Dictionary = data.get("hirings", {})
    if hirings.has("tomato"):
        world.helper_hiring.from_dict(hirings["tomato"])
    for entry in world.crop_areas:
        var crop := String(entry["crop"])
        if entry.has("hiring") and hirings.has(crop):
            (entry["hiring"] as HelperHiring).from_dict(hirings[crop])
    if hirings.has("cows"):
        _apply_cows(world, hirings["cows"])

    var piles: Dictionary = data.get("piles", {})
    world.tomato_pile.set_stored_total(int(piles.get("tomato", 0)))
    world.milk_station.pile.set_stored_total(int(piles.get("milk", 0)))
    world.feed_trough.pile.set_stored_total(int(piles.get("feed", 0)))
    for entry in world.crop_areas:
        if entry.has("pile"):
            (entry["pile"] as TomatoPile).set_stored_total(int(piles.get(String(entry["crop"]), 0)))

    var counter: Dictionary = data.get("counter", {})
    for item in counter:
        world.sales_counter.set_item_total(StringName(item), int(counter[item]))
    world.money_stack.set_balance(int(data.get("money_stack", 0)))

    var fields: Dictionary = data.get("fields", {})
    if fields.has("tomato"):
        _apply_grid(world, world.planting_grid, fields["tomato"], offline)
    for crop in world.crop_grids:
        if fields.has(String(crop)):
            _apply_grid(world, world.crop_grids[crop], fields[String(crop)], offline)

    world.mission_tracker.from_dict(data.get("mission", {}))

## Vacas compradas: a graduação da "loja de vacas" é o número de vacas extras.
## Sem o sinal de compra (que soma uma vaca e mostra aviso a cada passo).
static func _apply_cows(world: FarmWorld, hiring_data: Dictionary) -> void:
    var callback := Callable(world, "_on_cow_bought")
    var was_connected := world.cow_shop.grade_changed.is_connected(callback)
    if was_connected:
        world.cow_shop.grade_changed.disconnect(callback)
    world.cow_shop.from_dict(hiring_data)
    if was_connected:
        world.cow_shop.grade_changed.connect(callback)
    var target := world.cow_shop_pad.grade_offset + world.cow_shop.grade
    while world.cow_pen.get_cow_count() < target:
        if world.cow_pen.add_cow() == null:
            break

static func _apply_grid(world: FarmWorld, grid: PlantingGrid, cells: Dictionary, offline: float) -> void:
    var now := maxf(Time.get_ticks_msec() / 1000.0, 0.001)
    for cell_id in cells:
        if not grid.cells.has(cell_id):
            continue
        var entry: Dictionary = cells[cell_id]
        var state := String(entry.get("s", "SEEDED"))
        var cell: Dictionary = grid.cells[cell_id]
        if state == PlantingGrid.STATE_HARVESTED:
            cell["state"] = PlantingGrid.STATE_HARVESTED
            cell["planted_at"] = 0.0
            cell["remaining_yield"] = 0
            continue
        cell["state"] = "SEEDED"
        cell["planted_at"] = now
        cell["remaining_yield"] = 0
        var crop: CropPlant = world.call("_spawn_crop", Vector3.ZERO, cell_id)
        var elapsed := float(entry.get("e", 0.0)) + offline
        if state == PlantingGrid.STATE_RIPE:
            elapsed = maxf(elapsed, crop.elapsed_for_stage(CropPlant.STAGES.size() - 1))
        crop.growth_offset = elapsed
        # Avança já para o estágio certo (maduro dispara mark_ripe com a produção cheia).
        crop._process(0.0)
        if state == PlantingGrid.STATE_RIPE and cell["state"] == PlantingGrid.STATE_RIPE:
            var saved_yield := int(entry.get("y", 0))
            if saved_yield > 0:
                grid.set_remaining_yield(cell_id, saved_yield)
    # Ciclo de semeadura (SOW-CYCLE-004): com algo ainda por colher, as covas já
    # colhidas esperam o fim da colheita; sem nada pendente, reabrem.
    if grid.has_pending_crop():
        for cell in grid.cells.values():
            if cell["state"] == PlantingGrid.STATE_HARVESTED:
                world._harvest_phase_by_grid[grid] = true
                break
    else:
        grid.reopen_harvested()
