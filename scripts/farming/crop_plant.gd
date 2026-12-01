extends Node3D
class_name CropPlant

signal stage_changed(cell_id: String, stage: String)
signal ready_for_harvest(cell_id: String)

@export var cell_id: String = ""
## CROP-CORN-001: cultura da planta (arte dos estágios vem de CropCatalog).
@export var crop_id: StringName = &"tomato"
@export var accelerated_test_mode: bool = true
## GROW-002: duração (s) de cada estágio antes de avançar ao próximo, na ordem de
## STAGES (o último, READY_TO_HARVEST, não avança). Antes eram 15 s por estágio
## (60 s / 4); agora a semente/broto dura 20 s e cada fase ganhou +33%.
@export var stage_durations: PackedFloat32Array = PackedFloat32Array([20.0, 20.0, 20.0])
## Tempo total do plantio até ficar pronto para colher (soma de stage_durations).
var growth_duration: float:
	get:
		var total := 0.0
		for d in stage_durations:
			total += d
		return total
@export var cell_width: float = 1.15
## Largura máxima visível da planta em relação à célula. Acima de 1.0 a copa
## invade levemente a célula vizinha, como em jogos de fazenda cozy.
@export_range(0.8, 2.0, 0.05) var max_width_fraction: float = 1.15
## Altura máxima visível (unidades do mundo) de cada estágio, na ordem de STAGES.
@export var stage_heights: PackedFloat32Array = PackedFloat32Array([0.8, 1.05, 1.2, 1.35])
@export_range(0.0, 0.5, 0.01) var stage_pop_duration: float = 0.28

const STAGES := ["SPROUT", "FLOWERING", "GREEN_FRUIT", "READY_TO_HARVEST"]
const STAGE_ASSETS := [
	"res://assets/crops/tomato/stages/tomato_stage_01_sprout.png",
	"res://assets/crops/tomato/stages/tomato_stage_02_flowering.png",
	"res://assets/crops/tomato/stages/tomato_stage_03_green_2_fruits.png",
    "res://assets/crops/tomato/stages/tomato_stage_04_ripe_3_fruits.png"
]
# Mesmo limiar do recorte de alfa: remove o halo semitransparente de alguns PNGs
# e permite escrita de profundidade entre plantas vizinhas.
const ALPHA_CUTOFF := 0.5
const ALPHA_THRESHOLD := int(ALPHA_CUTOFF * 255.0)

# Retângulo opaco de cada PNG, calculado uma vez por textura e compartilhado.
static var _visible_rect_cache: Dictionary = {}
## FLICK-001: retângulos opacos já calculados (PNG 1254x1254) de todos os
## estágios. Calcular na hora exige ler a textura de volta da GPU e varrer
## ~400 mil pixels em GDScript: 25–55 ms no PC (bem mais no celular) na
## primeira vez que cada estágio aparecia — o "engasgo/piscada" ao carregar
## a abóbora e o milho. Se a arte mudar de tamanho, o cálculo volta a ser
## feito na hora (tools/flicker_smoke.gd confere a tabela).
const PRECOMPUTED_VISIBLE_RECTS := {
	"res://assets/crops/tomato/stages/tomato_stage_01_sprout.png": Rect2(126, 346, 975, 551),
	"res://assets/crops/tomato/stages/tomato_stage_02_flowering.png": Rect2(210, 354, 795, 521),
	"res://assets/crops/tomato/stages/tomato_stage_03_green_2_fruits.png": Rect2(172, 278, 903, 667),
	"res://assets/crops/tomato/stages/tomato_stage_04_ripe_3_fruits.png": Rect2(122, 282, 985, 755),
	"res://assets/crops/corn/stages/corn_stage_01_sprout.png": Rect2(284, 492, 681, 543),
	"res://assets/crops/corn/stages/corn_stage_02_young_five_leaves.png": Rect2(268, 150, 689, 937),
	"res://assets/crops/corn/stages/corn_stage_03_one_ear.png": Rect2(286, 84, 679, 951),
	"res://assets/crops/corn/stages/corn_stage_04_mature_two_ears.png": Rect2(246, 26, 761, 1143),
	"res://assets/crops/pumpkin/stages/pumpkin_stage_01_sprout.png": Rect2(296, 400, 645, 493),
	"res://assets/crops/pumpkin/stages/pumpkin_stage_02_flowering.png": Rect2(120, 300, 1009, 651),
	"res://assets/crops/pumpkin/stages/pumpkin_stage_03_green_fruit.png": Rect2(26, 214, 1185, 831),
	"res://assets/crops/pumpkin/stages/pumpkin_stage_04_ripe.png": Rect2(40, 240, 1169, 813),
}
const PRECOMPUTED_TEXTURE_SIZE := Vector2(1254, 1254)

var stage_index := -1
var planted_at := 0.0
## TBF-MVP-03: segundos de crescimento já acumulados antes de planted_at
## (planta restaurada de um save, incluindo o tempo com o jogo fechado).
var growth_offset := 0.0
var sprite: Sprite3D
## Ponto de onde os frutos se desprendem (meio da copa, onde estão os tomates).
var harvest_origin_marker: Marker3D
var is_harvested := false
var _pop_tween: Tween
var _shake_tween: Tween

func initialize(new_cell_id: String, timestamp: float) -> void:
	cell_id = new_cell_id
	planted_at = timestamp
	sprite = Sprite3D.new()
	sprite.name = "TomatoPlantSprite" if crop_id == &"tomato" else "%sPlantSprite" % String(crop_id).capitalize()
	sprite.billboard = BaseMaterial3D.BILLBOARD_ENABLED
	sprite.shaded = false
	sprite.double_sided = true
	sprite.alpha_cut = SpriteBase3D.ALPHA_CUT_DISCARD
	sprite.alpha_scissor_threshold = ALPHA_CUTOFF
	sprite.texture_filter = BaseMaterial3D.TEXTURE_FILTER_LINEAR_WITH_MIPMAPS
	# A base visível fica na origem do nó, sobre o sulco.
	sprite.centered = false
	sprite.region_enabled = true
	add_child(sprite)
	harvest_origin_marker = Marker3D.new()
	harvest_origin_marker.name = "HarvestOriginMarker"
	add_child(harvest_origin_marker)
	_update_stage(0)

func _process(_delta: float) -> void:
	if planted_at <= 0.0 or is_harvested:
		return
	var elapsed := get_growth_elapsed()
	var next_index := stage_for_elapsed(elapsed)
	if next_index != stage_index:
		_update_stage(next_index)

## Segundos de crescimento desde o plantio (0 se congelada por ferramenta).
func get_growth_elapsed() -> float:
	if planted_at <= 0.0:
		return 0.0
	return Time.get_ticks_msec() / 1000.0 - planted_at + growth_offset

## Segundos de crescimento em que o estágio `index` começa.
func elapsed_for_stage(index: int) -> float:
	var scale := 1.0 if accelerated_test_mode else 10.0
	var total := 0.0
	for i in mini(mini(index, stage_durations.size()), STAGES.size() - 1):
		total += stage_durations[i] * scale
	return total

## Estágio correspondente a elapsed segundos desde o plantio.
func stage_for_elapsed(elapsed: float) -> int:
	var scale := 1.0 if accelerated_test_mode else 10.0
	var threshold := 0.0
	for i in mini(stage_durations.size(), STAGES.size() - 1):
		threshold += stage_durations[i] * scale
		if elapsed < threshold:
			return i
	return STAGES.size() - 1

## Arte dos estágios desta cultura (tomate: STAGE_ASSETS).
func get_stage_assets() -> Array:
	return STAGE_ASSETS if crop_id == &"tomato" else CropCatalog.stage_assets(crop_id)

## Tamanho visível da planta no mundo (largura, altura) no estágio atual.
func get_visible_world_size() -> Vector2:
	if sprite == null or sprite.texture == null:
		return Vector2.ZERO
	return sprite.region_rect.size * sprite.pixel_size

func _update_stage(new_index: int) -> void:
	var previous_index := stage_index
	stage_index = clampi(new_index, 0, STAGES.size() - 1)
	var assets := get_stage_assets()
	var texture := load(assets[stage_index]) as Texture2D
	var region := _visible_rect(assets[stage_index], texture)
	sprite.texture = texture
	sprite.region_rect = region
	# Escala pelo conteúdo opaco (não pelo PNG inteiro com margens), limitada
	# pela altura do estágio e pela largura da célula.
	var target_height := stage_heights[mini(stage_index, stage_heights.size() - 1)]
	var target_width := cell_width * max_width_fraction
	sprite.pixel_size = minf(target_height / region.size.y, target_width / region.size.x)
	# Com centered = false o Sprite3D cresce para cima a partir do canto inferior
	# esquerdo; desloca metade da largura para centralizar no sulco.
	sprite.offset = Vector2(-region.size.x * 0.5, 0.0)
	sprite.position = Vector3(0.0, 0.02, 0.0)
	# Os tomates maduros ficam entre ~35% e ~75% da altura do desenho.
	harvest_origin_marker.position = Vector3(0.0, 0.02 + get_visible_world_size().y * 0.52, 0.0)
	if stage_pop_duration > 0.0 and is_inside_tree():
		_play_stage_pop(0.0 if previous_index < 0 else 0.82)
	stage_changed.emit(cell_id, STAGES[stage_index])
	if stage_index == STAGES.size() - 1 and not is_harvested:
		ready_for_harvest.emit(cell_id)

## Pontos de desprendimento dos frutos, espalhados pela copa visível e sempre
## acima do sulco. `count` pontos determinísticos para a mesma planta.
func get_harvest_origins(count: int, camera: Camera3D) -> Array[Vector3]:
	var size := get_visible_world_size()
	var right := camera.global_basis.x if camera else Vector3.RIGHT
	right = Vector3(right.x, 0.0, right.z).normalized() if right.length() > 0.001 else Vector3.RIGHT
	var toward_camera := camera.global_basis.z if camera else Vector3.BACK
	var rng := RandomNumberGenerator.new()
	rng.seed = hash(cell_id)
	var origins: Array[Vector3] = []
	for i in count:
		var lateral := (float(i) / maxf(1.0, float(count - 1)) - 0.5) * size.x * 0.55 if count > 1 else 0.0
		var height := size.y * rng.randf_range(0.34, 0.72)
		var point := global_position + Vector3(0.0, 0.02 + height, 0.0) + right * (lateral + rng.randf_range(-0.06, 0.06))
		# Levemente à frente do billboard da planta, para o fruto sair por cima das folhas.
		origins.append(point + toward_camera * 0.12)
	return origins

## Sacudida rápida quando os frutos se soltam. A planta não sai da célula.
func play_harvest_shake() -> void:
	if sprite == null or not is_inside_tree():
		return
	if _shake_tween and _shake_tween.is_valid():
		_shake_tween.kill()
	sprite.scale = Vector3.ONE
	_shake_tween = create_tween()
	_shake_tween.tween_property(sprite, "scale", Vector3(1.08, 0.92, 1.0), 0.07)
	_shake_tween.tween_property(sprite, "scale", Vector3(0.96, 1.05, 1.0), 0.08)
	_shake_tween.tween_property(sprite, "scale", Vector3.ONE, 0.12).set_trans(Tween.TRANS_BACK).set_ease(Tween.EASE_OUT)

## Compatibilidade com chamadas antigas. FarmWorld remove o nó visual quando
## a célula fica HARVESTED; nunca exibir um broto no terreno colhido.
func set_harvested() -> void:
	if is_harvested:
		return
	is_harvested = true
	visible = false

## Pequeno "pop" ao brotar (de 0) e ao trocar de estágio (de from_scale).
func _play_stage_pop(from_scale: float) -> void:
	if _pop_tween and _pop_tween.is_valid():
		_pop_tween.kill()
	sprite.scale = Vector3.ONE * maxf(from_scale, 0.01)
	_pop_tween = create_tween()
	_pop_tween.tween_property(sprite, "scale", Vector3.ONE, stage_pop_duration) \
		.set_trans(Tween.TRANS_BACK).set_ease(Tween.EASE_OUT)

static func _visible_rect(path: String, texture: Texture2D) -> Rect2:
	if _visible_rect_cache.has(path):
		return _visible_rect_cache[path]
	if PRECOMPUTED_VISIBLE_RECTS.has(path) and texture and texture.get_size() == PRECOMPUTED_TEXTURE_SIZE:
		_visible_rect_cache[path] = PRECOMPUTED_VISIBLE_RECTS[path]
		return PRECOMPUTED_VISIBLE_RECTS[path]
	var rect := _compute_visible_rect(texture.get_image())
	_visible_rect_cache[path] = rect
	return rect

## Recorta as margens quase transparentes do PNG para que todos os estágios
## sejam dimensionados pelo desenho real.
static func _compute_visible_rect(image: Image) -> Rect2:
	if image == null:
		return Rect2(0, 0, 1, 1)
	if image.is_compressed():
		image.decompress()
	if image.get_format() != Image.FORMAT_RGBA8:
		image.convert(Image.FORMAT_RGBA8)
	var width := image.get_width()
	var height := image.get_height()
	var pixels := image.get_data()
	var step := 2
	var min_x := width
	var min_y := height
	var max_x := -1
	var max_y := -1
	for y in range(0, height, step):
		var row := y * width * 4
		for x in range(0, width, step):
			if pixels[row + x * 4 + 3] >= ALPHA_THRESHOLD:
				min_x = mini(min_x, x)
				max_x = maxi(max_x, x)
				min_y = mini(min_y, y)
				max_y = maxi(max_y, y)
	if max_x < 0:
		return Rect2(0, 0, width, height)
	var left := maxi(0, min_x - step)
	var top := maxi(0, min_y - step)
	var right := mini(width, max_x + step + 1)
	var bottom := mini(height, max_y + step + 1)
	return Rect2(left, top, right - left, bottom - top)
