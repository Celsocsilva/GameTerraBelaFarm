extends Node
class_name Wallet
## Saldo do fazendeiro: o dinheiro recolhido das pilhas da base de dinheiro.
## É o estado reutilizável da economia: ferramentas, recursos e aceleração
## (etapas futuras) gastam daqui com can_afford()/spend(). set_balance() serve
## para restaurar um save.

signal balance_changed(balance: int, delta: int)
## TBF-MVP-04: cada ganho/gasto do jogo (não as correções do servidor), para o
## WalletSync enviar ao ledger. currency = &"cash" ou &"gold".
signal transaction(currency: StringName, amount: int, source: StringName)

## true enquanto o saldo é ajustado para o valor do servidor (não é ganho nem
## gasto do jogador: missões e o envio ao ledger ignoram).
var correcting := false

var _balance := 0
## Registro para testes: {"amount", "source"} de cada entrada/saída.
var history: Array[Dictionary] = []

func get_balance() -> int:
    return _balance

func add(amount: int, source: StringName = &"") -> void:
    if amount <= 0:
        return
    _balance += amount
    history.append({"amount": amount, "source": source})
    transaction.emit(&"cash", amount, source)
    balance_changed.emit(_balance, amount)

func can_afford(amount: int) -> bool:
    return amount >= 0 and amount <= _balance

## Gasta saldo (compras futuras). Retorna false, sem gastar, se não houver saldo.
func spend(amount: int, reason: StringName = &"") -> bool:
    if amount <= 0 or amount > _balance:
        return false
    _balance -= amount
    history.append({"amount": -amount, "source": reason})
    transaction.emit(&"cash", -amount, reason)
    balance_changed.emit(_balance, -amount)
    return true

## Restauração de save.
func set_balance(value: int) -> void:
    var target := maxi(value, 0)
    var delta := target - _balance
    _balance = target
    if delta != 0:
        balance_changed.emit(_balance, delta)

# --- Moedas de ouro (FV-HUD-002) -------------------------------------------
# Moeda premium separada do dinheiro (maços). Ainda não há fonte de ganho
# definida: começa em 0 e o HUD só exibe. set_gold() serve para save/testes.

signal gold_changed(gold: int, delta: int)

var _gold := 0
## Registro das moedas de ouro (separado de history, que é só dinheiro).
var gold_history: Array[Dictionary] = []

func get_gold() -> int:
    return _gold

func add_gold(amount: int, source: StringName = &"") -> void:
    if amount <= 0:
        return
    _gold += amount
    gold_history.append({"amount": amount, "source": source})
    transaction.emit(&"gold", amount, source)
    gold_changed.emit(_gold, amount)

func spend_gold(amount: int, reason: StringName = &"") -> bool:
    if amount <= 0 or amount > _gold:
        return false
    _gold -= amount
    gold_history.append({"amount": -amount, "source": reason})
    transaction.emit(&"gold", -amount, reason)
    gold_changed.emit(_gold, -amount)
    return true

func set_gold(value: int) -> void:
    var target := maxi(value, 0)
    var delta := target - _gold
    _gold = target
    if delta != 0:
        gold_changed.emit(_gold, delta)

## TBF-MVP-04: ajusta para o saldo do servidor (+ o que ainda não foi enviado).
## Não conta como ganho/gasto: não move missões nem gera nova operação.
func apply_server_balance(cash: int, gold: int) -> void:
    correcting = true
    set_balance(cash)
    set_gold(gold)
    correcting = false
