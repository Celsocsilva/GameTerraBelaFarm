extends Control
class_name AccountPrompt
## TBF-MVP-02/03: pergunta ao jogador o que fazer quando duas fazendas se
## encontram, sem nunca mesclar nem apagar nada:
##  - conta Google/Facebook já ligada a outra fazenda (Session.account_conflict);
##  - save da nuvem mudou em outro aparelho e este também avançou
##    (GameSave.cloud_conflict).
## Mesmo visual das Configurações (creme + madeira). Textos em ui.csv (ACCOUNT_*).

signal answered(choice: int)

enum Kind { NONE, LINK_CONFLICT, SAVE_CONFLICT }

const WOOD := Color("#86502b")
const WOOD_DARK := Color("#60371f")
const CREAM := Color("#fff0cd")
const TEXT := Color("#613817")
const GREEN := Color("#74c82e")
const ORANGE := Color("#f4a23a")
const CARD_WIDTH := 520.0

var kind: int = Kind.NONE
var _card: PanelContainer
var _title: Label
var _message: Label
var _left: Button
var _right: Button

func _ready() -> void:
    mouse_filter = Control.MOUSE_FILTER_IGNORE
    set_anchors_and_offsets_preset(Control.PRESET_FULL_RECT)
    _build()
    visible = false
    resized.connect(_layout)
    var session := Services.session()
    if session:
        session.account_conflict.connect(_on_account_conflict)
    var saves := Services.game_save()
    if saves:
        saves.cloud_conflict.connect(_on_cloud_conflict)

func is_open() -> bool:
    return visible

## Escolha 0 = botão da esquerda (manter esta fazenda / este aparelho),
## 1 = botão da direita (outra fazenda / nuvem). Também usado pelos testes.
func choose(choice: int) -> void:
    var current := kind
    kind = Kind.NONE
    visible = false
    answered.emit(choice)
    if current == Kind.LINK_CONFLICT and Services.session():
        Services.session().resolve_conflict(choice == 1)
    elif current == Kind.SAVE_CONFLICT and Services.game_save():
        Services.game_save().resolve_cloud_conflict(choice == 1)

func _on_account_conflict(provider: String, details: Dictionary) -> void:
    var current: Dictionary = details.get("current_farm", {})
    var other: Dictionary = details.get("other_farm", {})
    _show(Kind.LINK_CONFLICT, "ACCOUNT_CONFLICT_TITLE",
        tr("ACCOUNT_CONFLICT_TEXT") % [_provider_name(provider), _farm_line(current), _farm_line(other)],
        "ACCOUNT_KEEP_THIS_FARM", "ACCOUNT_USE_OTHER_FARM")

func _on_cloud_conflict(local_summary: Dictionary, cloud_summary: Dictionary) -> void:
    _show(Kind.SAVE_CONFLICT, "SAVE_CONFLICT_TITLE",
        tr("SAVE_CONFLICT_TEXT") % [_save_line(local_summary), _save_line(cloud_summary)],
        "SAVE_KEEP_DEVICE", "SAVE_USE_CLOUD")

func _farm_line(farm: Dictionary) -> String:
    return tr("ACCOUNT_FARM_LINE") % [int(farm.get("save_revision", 0)), _date(String(farm.get("save_updated_at", "")))]

func _save_line(summary: Dictionary) -> String:
    var when := int(summary.get("saved_at_unix", 0))
    var date := Time.get_datetime_string_from_unix_time(when, true) if when > 0 else "-"
    return tr("SAVE_LINE") % [int(summary.get("level", 1)), int(summary.get("cash", 0)), date]

func _date(iso: String) -> String:
    return iso.replace("T", " ").trim_suffix("Z") if iso != "" else "-"

static func _provider_name(provider: String) -> String:
    return {"google": "Google", "facebook": "Facebook", "apple": "Apple"}.get(provider, provider)

func _show(new_kind: int, title_key: String, message: String, left_key: String, right_key: String) -> void:
    kind = new_kind
    _title.text = tr(title_key)
    _message.text = message
    _left.text = tr(left_key)
    _right.text = tr(right_key)
    visible = true
    _layout()

func _build() -> void:
    var dim := ColorRect.new()
    dim.name = "Dim"
    dim.color = Color(0.07, 0.05, 0.02, 0.73)
    dim.mouse_filter = Control.MOUSE_FILTER_STOP
    add_child(dim)
    dim.set_anchors_and_offsets_preset(Control.PRESET_FULL_RECT)
    _card = PanelContainer.new()
    _card.name = "Card"
    _card.add_theme_stylebox_override("panel", _style(CREAM, WOOD_DARK, 7, 26))
    add_child(_card)
    var margins := MarginContainer.new()
    for side in ["left", "right", "top", "bottom"]:
        margins.add_theme_constant_override("margin_" + side, 22)
    _card.add_child(margins)
    var body := VBoxContainer.new()
    body.add_theme_constant_override("separation", 16)
    margins.add_child(body)
    _title = _label(28)
    _title.horizontal_alignment = HORIZONTAL_ALIGNMENT_CENTER
    body.add_child(_title)
    _message = _label(18)
    _message.autowrap_mode = TextServer.AUTOWRAP_WORD_SMART
    _message.custom_minimum_size = Vector2(CARD_WIDTH - 60.0, 0.0)
    body.add_child(_message)
    var row := HBoxContainer.new()
    row.add_theme_constant_override("separation", 12)
    body.add_child(row)
    _left = _button("KeepButton", GREEN)
    _left.pressed.connect(choose.bind(0))
    row.add_child(_left)
    _right = _button("SwitchButton", ORANGE)
    _right.pressed.connect(choose.bind(1))
    row.add_child(_right)

func _layout() -> void:
    if not is_node_ready() or not visible:
        return
    var width := minf(CARD_WIDTH, size.x - 24.0)
    _card.size = Vector2(width, 0.0)
    var card_size := Vector2(width, _card.get_combined_minimum_size().y)
    _card.size = card_size
    _card.position = ((size - card_size) * 0.5).round()

func _label(font_size: int) -> Label:
    var l := Label.new()
    l.auto_translate_mode = Node.AUTO_TRANSLATE_MODE_DISABLED
    l.add_theme_font_override("font", UiStyle.font())
    l.add_theme_font_size_override("font_size", font_size)
    l.add_theme_color_override("font_color", TEXT)
    l.mouse_filter = Control.MOUSE_FILTER_IGNORE
    return l

func _button(button_name: String, color: Color) -> Button:
    var b := Button.new()
    b.name = button_name
    b.auto_translate_mode = Node.AUTO_TRANSLATE_MODE_DISABLED
    b.custom_minimum_size = Vector2(0, 56)
    b.size_flags_horizontal = Control.SIZE_EXPAND_FILL
    b.add_theme_font_size_override("font_size", 18)
    b.add_theme_color_override("font_color", Color.WHITE)
    b.add_theme_color_override("font_hover_color", Color.WHITE)
    b.add_theme_color_override("font_focus_color", Color.WHITE)
    b.add_theme_stylebox_override("normal", _style(color, WOOD, 2, 14))
    b.add_theme_stylebox_override("hover", _style(color.lightened(0.12), WOOD, 2, 14))
    b.add_theme_stylebox_override("pressed", _style(color.darkened(0.1), WOOD, 2, 14))
    return b

func _style(bg: Color, outline: Color, border: int, radius: int) -> StyleBoxFlat:
    var box := StyleBoxFlat.new()
    box.bg_color = bg
    box.border_color = outline
    box.set_border_width_all(border)
    box.set_corner_radius_all(radius)
    box.content_margin_left = 10
    box.content_margin_right = 10
    box.content_margin_top = 6
    box.content_margin_bottom = 6
    return box
