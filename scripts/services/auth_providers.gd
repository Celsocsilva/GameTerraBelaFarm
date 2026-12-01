extends Node
class_name AuthProviders
## TBF-MVP-02: obtém o token do provedor (Google / Facebook) no aparelho para o
## backend validar. O jogo nunca confia na identidade declarada pelo app: só
## repassa o token, e o servidor confere assinatura, emissor, audience e nonce.
##
## A parte nativa fica no plugin Android "TerraBelaAuth" (android-plugins/terrabela-auth:
## Credential Manager para o Google, Facebook Login SDK para o Facebook). Contrato:
##   google_sign_in(server_client_id: String, nonce: String)
##       -> sinal google_result(ok: bool, id_token: String, error: String)
##   facebook_login()
##       -> sinal facebook_result(ok: bool, access_token: String, error: String)
## Sem o plugin (PC, editor, build atual) os provedores aparecem como indisponíveis
## e o jogo segue como visitante.

const PLUGIN_SINGLETON := "TerraBelaAuth"
## Client ID "Web" do Google Cloud usado como audience do ID token (público,
## não é segredo). Preencher em Project Settings quando o projeto Google existir.
const SETTING_GOOGLE_CLIENT_ID := "terrabela/auth/google_server_client_id"
## App ID do Facebook (público). Sem ele a exportação não põe o SDK no manifest.
const SETTING_FACEBOOK_APP_ID := "terrabela/auth/facebook_app_id"
const PROVIDERS: Array[String] = ["google", "facebook"]
const TIMEOUT_SECONDS := 120.0

## Para testes automatizados: Callable(provider) -> Dictionary no mesmo formato
## de request_token(). Fica vazio no jogo.
var test_override: Callable = Callable()

func _plugin() -> Object:
    return Engine.get_singleton(PLUGIN_SINGLETON) if Engine.has_singleton(PLUGIN_SINGLETON) else null

func is_available(provider: String) -> bool:
    if test_override.is_valid():
        return true
    var plugin := _plugin()
    if plugin == null:
        return false
    if provider == "google":
        return _plugin_has(plugin, "google_sign_in") and google_client_id() != ""
    if provider == "facebook":
        return _plugin_has(plugin, "facebook_login") and facebook_app_id() != ""
    return false

## No Android o plugin é um JNISingleton: os métodos Java (@UsedByGodot) não aparecem
## em has_method(), só em has_java_method(). Fora do Android (testes) vale has_method().
static func _plugin_has(plugin: Object, method: String) -> bool:
    if plugin.has_method("has_java_method"):
        return bool(plugin.call("has_java_method", method))
    return plugin.has_method(method)

static func google_client_id() -> String:
    return String(ProjectSettings.get_setting(SETTING_GOOGLE_CLIENT_ID, "")).strip_edges()

static func facebook_app_id() -> String:
    return String(ProjectSettings.get_setting(SETTING_FACEBOOK_APP_ID, "")).strip_edges()

## Abre o fluxo do provedor. Devolve {"ok", "payload" (campos para a API),
## "error" ("provider_unavailable" | "canceled" | mensagem do plugin)}.
func request_token(provider: String) -> Dictionary:
    if test_override.is_valid():
        return test_override.call(provider)
    if not is_available(provider):
        return {"ok": false, "error": "provider_unavailable"}
    var plugin := _plugin()
    if provider == "google":
        var nonce := Crypto.new().generate_random_bytes(16).hex_encode()
        plugin.call("google_sign_in", google_client_id(), nonce)
        var r := await _wait_signal(plugin, "google_result")
        if not r["ok"]:
            return r
        return {"ok": true, "payload": {"id_token": r["token"], "nonce": nonce}}
    plugin.call("facebook_login")
    var f := await _wait_signal(plugin, "facebook_result")
    if not f["ok"]:
        return f
    return {"ok": true, "payload": {"access_token": f["token"]}}

func _wait_signal(plugin: Object, signal_name: String) -> Dictionary:
    var box := {"done": false, "ok": false, "token": "", "error": "timeout"}
    var handler := func(ok: bool, token: String, error: String) -> void:
        box["done"] = true
        box["ok"] = ok and token != ""
        box["token"] = token
        box["error"] = "" if box["ok"] else (error if error != "" else "canceled")
    plugin.connect(signal_name, handler, CONNECT_ONE_SHOT)
    var waited := 0.0
    while not box["done"] and waited < TIMEOUT_SECONDS:
        await get_tree().create_timer(0.25).timeout
        waited += 0.25
    if not box["done"] and plugin.is_connected(signal_name, handler):
        plugin.disconnect(signal_name, handler)
    return {"ok": box["ok"], "token": box["token"], "error": box["error"]}
