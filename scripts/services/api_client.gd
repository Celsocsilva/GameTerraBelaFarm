extends Node
class_name ApiClient
## TBF-MVP-02/03: cliente HTTPS da API do backend (`/api/v1`). Cada chamada usa
## um HTTPRequest próprio e devolve um Dictionary:
##   {"ok": bool, "status": int (0 = sem rede), "body": Dictionary,
##    "code": String (error.code da API ou "network_error"), "network_error": bool}
## Nunca registra tokens no log.

## Endereço de produção e do QA local (XAMPP). Os dois podem ser trocados em
## Project Settings (terrabela/api/*) sem mexer no código.
const DEFAULT_PROD_URL := "https://skyplan.com.br/terrabelafarm_app/api/v1"
const DEFAULT_QA_URL := "http://localhost/terrabelafarm_app/api/v1"
const SETTING_PROD_URL := "terrabela/api/base_url"
const SETTING_QA_URL := "terrabela/api/base_url_debug"
## Arquivo opcional no aparelho/PC que fixa o servidor (ex.: IP do PC na rede
## local para testar o QA no celular): [api] base_url="http://192.168.0.10/terrabelafarm_app/api/v1"
const OVERRIDE_FILE := "user://server.cfg"
const TIMEOUT_SECONDS := 15.0
const APP_VERSION_FALLBACK := "0.4.0"

var base_url := ""

func _ready() -> void:
    if base_url == "":
        base_url = resolve_base_url()

## Ordem: variável TBF_API_URL > user://server.cfg > Project Settings
## (debug -> QA, release -> produção) > padrões acima.
static func resolve_base_url() -> String:
    var env := OS.get_environment("TBF_API_URL").strip_edges()
    if env != "":
        return env.trim_suffix("/")
    var cfg := ConfigFile.new()
    if cfg.load(OVERRIDE_FILE) == OK:
        var custom := String(cfg.get_value("api", "base_url", "")).strip_edges()
        if custom != "":
            return custom.trim_suffix("/")
    # No celular o Android bloqueia http:// sem cadeado: a build de teste usa a produção (https).
    if OS.is_debug_build() and not OS.has_feature("mobile"):
        return String(ProjectSettings.get_setting(SETTING_QA_URL, DEFAULT_QA_URL)).trim_suffix("/")
    return String(ProjectSettings.get_setting(SETTING_PROD_URL, DEFAULT_PROD_URL)).trim_suffix("/")

static func app_version() -> String:
    var v := String(ProjectSettings.get_setting("application/config/version", ""))
    return v if v != "" else APP_VERSION_FALLBACK

## Chamada JSON. `body` null = sem corpo (GET/DELETE).
func call_api(method: int, path: String, body: Variant = null, access_token: String = "") -> Dictionary:
    var http := HTTPRequest.new()
    http.timeout = TIMEOUT_SECONDS
    http.use_threads = true
    add_child(http)
    var headers := PackedStringArray([
        "Accept: application/json",
        "User-Agent: TerraBelaFarm/%s (%s)" % [app_version(), OS.get_name()],
    ])
    var payload := ""
    if body != null:
        headers.append("Content-Type: application/json")
        payload = JSON.stringify(body)
    if access_token != "":
        headers.append("Authorization: Bearer " + access_token)
    var url := base_url + (path if path.begins_with("/") else "/" + path)
    var err := http.request(url, headers, method, payload)
    if err != OK:
        http.queue_free()
        return _network_failure()
    var result: Array = await http.request_completed
    http.queue_free()
    var transport: int = result[0]
    var status: int = result[1]
    var raw: PackedByteArray = result[3]
    if transport != HTTPRequest.RESULT_SUCCESS or status == 0:
        return _network_failure()
    var parsed: Variant = null
    if raw.size() > 0:
        parsed = JSON.parse_string(raw.get_string_from_utf8())
    var data: Dictionary = parsed if parsed is Dictionary else {}
    var code := ""
    if data.get("error") is Dictionary:
        code = String((data["error"] as Dictionary).get("code", ""))
    return {
        "ok": status >= 200 and status < 300,
        "status": status,
        "body": data,
        "code": code if code != "" or (status >= 200 and status < 300) else "http_%d" % status,
        "network_error": false,
    }

func _network_failure() -> Dictionary:
    return {"ok": false, "status": 0, "body": {}, "code": "network_error", "network_error": true}
