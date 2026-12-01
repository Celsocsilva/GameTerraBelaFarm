extends Node
class_name SessionService
## Autoload "Session" (TBF-MVP-02): identidade do jogador no backend.
##
## - Primeiro acesso: entra como visitante sem cadastro (POST /auth/guest). O
##   segredo do visitante e o refresh token ficam no SecureStore.
## - Sem rede: o jogo segue normalmente (estado OFFLINE) e tenta de novo com
##   espera crescente (15 s ... 5 min).
## - Google / Facebook: vincula à fazenda atual (POST /auth/link). Se a conta
##   do provedor já tem outra fazenda, nada é mesclado: emite account_conflict e
##   o jogador escolhe manter esta fazenda ou entrar na outra (POST /auth/<provider>).
## - Novo aparelho: "entrar com Google/Facebook" restaura a fazenda vinculada.
## A sessão só começa quando o jogo chama start() (a tela de carregamento), para
## os testes automáticos não tocarem a rede.

signal state_changed(state: int)
## Jogador da sessão mudou (primeira conexão, troca de fazenda).
signal player_changed(player_id: String)
## Resultado de link/login com provedor: {"ok", "provider", "code", "action"}.
signal provider_finished(result: Dictionary)
## A conta do provedor já pertence a outra fazenda. `details` traz current_farm e other_farm.
signal account_conflict(provider: String, details: Dictionary)

enum State { IDLE, CONNECTING, ONLINE, OFFLINE }

const RETRY_MIN := 15.0
const RETRY_MAX := 300.0
## Renova o access token um pouco antes de vencer.
const REFRESH_MARGIN := 60.0

var state: int = State.IDLE
var player_id := ""
var api: ApiClient
var providers: AuthProviders
var store := SecureStore.new()
## Provedores vinculados a esta fazenda (de GET /me).
var linked: Array[String] = []

var _creds: Dictionary = {}
var _access := ""
var _access_expires_at := 0.0
var _started := false
var _connecting := false
var _retry_delay := RETRY_MIN
var _retry_at := -1.0
## Guardado entre o conflito e a escolha do jogador.
var _pending_provider := ""
var _pending_payload: Dictionary = {}

func _ready() -> void:
    api = ApiClient.new()
    api.name = "ApiClient"
    add_child(api)
    providers = AuthProviders.new()
    providers.name = "AuthProviders"
    add_child(providers)
    set_process(false)

## Começa (ou retoma) a sessão. Idempotente.
func start() -> void:
    if _started:
        return
    _started = true
    _creds = store.load_data()
    player_id = String(_creds.get("player_id", ""))
    linked.clear()
    for provider in _creds.get("linked", []):
        linked.append(String(provider))
    set_process(true)
    connect_now()

func is_online() -> bool:
    return state == State.ONLINE

func is_guest_only() -> bool:
    return linked.is_empty()

func get_api_url() -> String:
    return api.base_url

func _process(_delta: float) -> void:
    var now := _now()
    if state == State.OFFLINE and _retry_at > 0.0 and now >= _retry_at and not _connecting:
        connect_now()
    elif state == State.ONLINE and _access_expires_at > 0.0 and now >= _access_expires_at - REFRESH_MARGIN and not _connecting:
        connect_now()

## Conecta: refresh token -> credencial do visitante -> novo visitante.
func connect_now() -> void:
    if _connecting:
        return
    _connecting = true
    if state != State.ONLINE:
        _set_state(State.CONNECTING)
    var result := await _authenticate()
    _connecting = false
    if result.get("network_error", false):
        _go_offline()
        return
    if not result.get("ok", false):
        push_warning("Session: autenticação recusada (%s)." % String(result.get("code", "")))
        _go_offline()
        return
    _retry_delay = RETRY_MIN
    _retry_at = -1.0
    _set_state(State.ONLINE)
    await refresh_profile()

func _authenticate() -> Dictionary:
    var refresh := String(_creds.get("refresh_token", ""))
    if refresh != "":
        var r := await api.call_api(HTTPClient.METHOD_POST, "/auth/refresh", {"refresh_token": refresh})
        if r["ok"]:
            _accept_tokens(r["body"], String(_creds.get("player_id", "")))
            return r
        if r["network_error"]:
            return r
        # Refresh vencido/reutilizado: cai para a credencial do visitante.
        _creds.erase("refresh_token")
    if _creds.has("guest_id") and _creds.has("guest_secret"):
        var g := await api.call_api(HTTPClient.METHOD_POST, "/auth/guest", {"guest_id": _creds["guest_id"], "guest_secret": _creds["guest_secret"]})
        if g["ok"]:
            _accept_tokens(g["body"], String(g["body"].get("player_id", "")))
            return g
        if g["network_error"] or g["status"] != 401:
            return g
        # Visitante não existe mais no servidor (ex.: banco de QA recriado):
        # guarda a credencial antiga e cria outro visitante. O save local fica.
        _archive_current_account("guest_rejected")
        _creds.erase("guest_id")
        _creds.erase("guest_secret")
        _creds.erase("player_id")
    if String(_creds.get("player_id", "")) != "" and not _creds.has("guest_id"):
        # Conta só de provedor (entrou com Google/Facebook) e a sessão caiu:
        # não cria visitante por cima; pede novo login pelo provedor.
        return {"ok": false, "code": "provider_login_required", "network_error": false}
    var created := await api.call_api(HTTPClient.METHOD_POST, "/auth/guest", {"locale": TranslationServer.get_locale().left(16)})
    if created["ok"]:
        var body: Dictionary = created["body"]
        _creds["guest_id"] = String(body.get("guest_id", ""))
        _creds["guest_secret"] = String(body.get("guest_secret", ""))
        _accept_tokens(body, String(body.get("player_id", "")))
    return created

func _accept_tokens(body: Dictionary, new_player_id: String) -> void:
    _access = String(body.get("access_token", ""))
    _access_expires_at = _now() + float(body.get("access_expires_in", 3600))
    if body.has("refresh_token"):
        _creds["refresh_token"] = String(body["refresh_token"])
    var changed := new_player_id != "" and new_player_id != player_id
    if new_player_id != "":
        player_id = new_player_id
        _creds["player_id"] = new_player_id
    store.save_data(_creds)
    if changed:
        player_changed.emit(player_id)

func _go_offline() -> void:
    _set_state(State.OFFLINE)
    _retry_at = _now() + _retry_delay
    _retry_delay = minf(_retry_delay * 2.0, RETRY_MAX)

func _set_state(value: int) -> void:
    if state == value:
        return
    state = value
    state_changed.emit(state)

## Chamada autenticada com renovação automática (uma vez) em 401.
func authed(method: int, path: String, body: Variant = null) -> Dictionary:
    if state != State.ONLINE or _access == "":
        return {"ok": false, "status": 0, "body": {}, "code": "offline", "network_error": true}
    var r := await api.call_api(method, path, body, _access)
    if r["status"] == 401 and String(r["code"]) in ["token_expired", "unauthorized"]:
        _access = ""
        await connect_now()
        if state != State.ONLINE:
            return r
        r = await api.call_api(method, path, body, _access)
    elif r["network_error"]:
        _go_offline()
    return r

## Atualiza os vínculos a partir de GET /me.
func refresh_profile() -> Dictionary:
    var r := await authed(HTTPClient.METHOD_GET, "/me")
    if r["ok"]:
        linked.clear()
        for item in r["body"].get("identities", []):
            var provider := String((item as Dictionary).get("provider", ""))
            if provider != "guest" and provider != "":
                linked.append(provider)
        _creds["linked"] = linked.duplicate()
        store.save_data(_creds)
    return r

# --- Google / Facebook --------------------------------------------------------

func is_provider_available(provider: String) -> bool:
    return providers.is_available(provider)

func is_linked(provider: String) -> bool:
    return linked.has(provider)

## Vincula o provedor à fazenda atual. Resultado em provider_finished; conflito
## em account_conflict.
func link_provider(provider: String) -> Dictionary:
    if not is_online():
        return _finish({"ok": false, "provider": provider, "code": "offline", "action": "link"})
    var token := await providers.request_token(provider)
    if not token.get("ok", false):
        return _finish({"ok": false, "provider": provider, "code": String(token.get("error", "canceled")), "action": "link"})
    var payload: Dictionary = (token["payload"] as Dictionary).duplicate()
    var body := payload.duplicate()
    body["provider"] = provider
    var r := await authed(HTTPClient.METHOD_POST, "/auth/link", body)
    if r["ok"]:
        await refresh_profile()
        return _finish({"ok": true, "provider": provider, "code": "linked", "action": "link"})
    if r["code"] == "account_conflict":
        _pending_provider = provider
        _pending_payload = payload
        var details: Dictionary = (r["body"].get("error", {}) as Dictionary).duplicate()
        account_conflict.emit(provider, details)
        return {"ok": false, "provider": provider, "code": "account_conflict", "action": "link"}
    return _finish({"ok": false, "provider": provider, "code": String(r["code"]), "action": "link"})

## Escolha do jogador no conflito: false = manter esta fazenda (nada muda);
## true = entrar na outra fazenda com o mesmo token do provedor.
func resolve_conflict(switch_to_other_farm: bool) -> Dictionary:
    var provider := _pending_provider
    var payload := _pending_payload
    _pending_provider = ""
    _pending_payload = {}
    if provider == "":
        return {"ok": false, "code": "no_conflict"}
    if not switch_to_other_farm:
        return _finish({"ok": true, "provider": provider, "code": "kept_current_farm", "action": "conflict"})
    return await _login_with_payload(provider, payload)

## "Já tenho conta": entra direto com o provedor (novo aparelho). A fazenda de
## visitante deste aparelho fica guardada (credencial e save local de backup).
func login_with_provider(provider: String) -> Dictionary:
    var token := await providers.request_token(provider)
    if not token.get("ok", false):
        return _finish({"ok": false, "provider": provider, "code": String(token.get("error", "canceled")), "action": "login"})
    return await _login_with_payload(provider, token["payload"])

func _login_with_payload(provider: String, payload: Dictionary) -> Dictionary:
    var r := await api.call_api(HTTPClient.METHOD_POST, "/auth/" + provider, payload)
    if not r["ok"]:
        if r["network_error"]:
            _go_offline()
        return _finish({"ok": false, "provider": provider, "code": String(r["code"]), "action": "login"})
    var body: Dictionary = r["body"]
    var new_id := String(body.get("player_id", ""))
    if new_id != player_id:
        _archive_current_account("switched_to_" + provider)
        _creds.erase("guest_id")
        _creds.erase("guest_secret")
    _accept_tokens(body, new_id)
    _set_state(State.ONLINE)
    await refresh_profile()
    return _finish({"ok": true, "provider": provider, "code": "logged_in", "action": "login"})

## Guarda a credencial da fazenda atual antes de trocar (nada é apagado).
func _archive_current_account(reason: String) -> void:
    if player_id == "" and not _creds.has("guest_id"):
        return
    var previous: Array = _creds.get("previous_accounts", [])
    previous.append({
        "player_id": player_id,
        "guest_id": _creds.get("guest_id", ""),
        "guest_secret": _creds.get("guest_secret", ""),
        "reason": reason,
        "archived_at": Time.get_datetime_string_from_system(true),
    })
    _creds["previous_accounts"] = previous
    _creds.erase("refresh_token")
    store.save_data(_creds)

func _finish(result: Dictionary) -> Dictionary:
    provider_finished.emit(result)
    return result

func _now() -> float:
    return Time.get_ticks_msec() / 1000.0
