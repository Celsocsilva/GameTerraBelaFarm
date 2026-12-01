extends RefCounted
class_name Services
## Acesso aos autoloads de serviço (Session, GameSave) sem citar o nome global.
## Os testes rodam com `-s script` e nesse modo o GDScript não conhece os nomes
## dos autoloads; aqui a busca é pelo nó em /root e devolve null se não existir.

static func _root() -> Node:
    var loop := Engine.get_main_loop()
    return (loop as SceneTree).root if loop is SceneTree else null

static func session() -> SessionService:
    var root := _root()
    return root.get_node_or_null("Session") as SessionService if root else null

static func game_save() -> GameSaveService:
    var root := _root()
    return root.get_node_or_null("GameSave") as GameSaveService if root else null

## true quando o Godot roda um script de teste (`-s tools/...`): o jogo usa o
## SceneTree padrão, sem script. Os testes não tocam a rede nem o save real.
static func is_test_run() -> bool:
    var loop := Engine.get_main_loop()
    return loop != null and loop.get_script() != null
