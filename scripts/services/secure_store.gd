extends RefCounted
class_name SecureStore
## TBF-MVP-02: guarda credenciais da conta (segredo do visitante, refresh token)
## num arquivo cifrado (AES-256) na área privada do app (user://). No Android
## essa pasta só é acessível pelo próprio app; a chave depende do aparelho, então
## o arquivo copiado para outro aparelho não abre. Não é um cofre de hardware
## (Keystore): quando houver plugin nativo, ele substitui este armazenamento sem
## mudar quem o usa. A escrita é atômica (arquivo temporário + renomear).

const DEFAULT_PATH := "user://account.dat"

var path := DEFAULT_PATH

func _init(p_path: String = DEFAULT_PATH) -> void:
    path = p_path

func _key() -> String:
    var device := OS.get_unique_id()
    if device == "":
        device = "tbf-desktop"
    return ("terrabela-account:" + device).sha256_text()

func load_data() -> Dictionary:
    if not FileAccess.file_exists(path):
        return {}
    var file := FileAccess.open_encrypted_with_pass(path, FileAccess.READ, _key())
    if file == null:
        push_warning("SecureStore: credenciais ilegíveis (outro aparelho ou arquivo corrompido).")
        return {}
    var parsed: Variant = JSON.parse_string(file.get_as_text())
    file.close()
    return parsed if parsed is Dictionary else {}

func save_data(data: Dictionary) -> bool:
    var tmp := path + ".tmp"
    var file := FileAccess.open_encrypted_with_pass(tmp, FileAccess.WRITE, _key())
    if file == null:
        push_error("SecureStore: não foi possível gravar as credenciais.")
        return false
    file.store_string(JSON.stringify(data))
    file.close()
    var dir := DirAccess.open(path.get_base_dir())
    if dir == null:
        return false
    if dir.rename(tmp.get_file(), path.get_file()) != OK:
        dir.remove(path.get_file())
        return dir.rename(tmp.get_file(), path.get_file()) == OK
    return true

func clear() -> void:
    if FileAccess.file_exists(path):
        DirAccess.remove_absolute(ProjectSettings.globalize_path(path))
