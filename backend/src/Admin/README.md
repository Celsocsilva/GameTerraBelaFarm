# Backoffice (`/admin`)

Servido pelo mesmo `index.php` da API: `/admin` não é uma pasta, é uma rota. O código fica na pasta privada
(`terrabelafarm_app/src/Admin`), fora da área pública.

```text
src/Admin/
  Http/          núcleo da requisição
    AdminApp.php     sessão (cookie seguro), CSRF, CSP, flash, auditoria, act() com RBAC + PRG
    Router.php       tabela de rotas: verbo + caminho + permissão -> controlador
    AdminError.php   erro de negócio com mensagem segura para o operador
  Security/      autenticação e autorização
    AdminAuth.php    login, bloqueio, sessões, link de configuração, 2FA
    Rbac.php         papéis e permissões
    Totp.php         códigos TOTP (RFC 6238)
  Controllers/   telas, uma classe por área (todas estendem Controller)
    AuthController       login, 2FA, link de configuração, sair
    DashboardController  painel e recálculo de métricas
    PlayersController    jogadores, carteira, benefício, sessões, exportação LGPD
    EconomyController    ledger, compras, produtos
    ConfigController     Remote Config, eventos, testes A/B
    CampaignsController  campanhas push e calendário
    RulesController      regras de benefício
    SystemController     sistema/backup, auditoria, usuários, minha conta
  View/          apresentação
    Layout.php       moldura: menu lateral flutuante (recolhe/expande) + barra do topo fixa + conteúdo
    Menu.php         grupos e itens do menu (rótulo, permissão, ícone)
    Icons.php        ícones SVG inline (sem fonte nem CDN)
    View.php         componentes: tabela, KPI, gráfico SVG, paginação, badges, datas
    assets/admin.css estilos (claro/escuro), entram inline com o nonce da CSP
```

## Regras

- **Sem JavaScript.** Recolher/expandir o menu é um formulário POST com CSRF (`/admin/nav`) que grava a
  preferência no cookie `tbf_admin_nav` e volta para a mesma tela; a gaveta do celular é só CSS.
- **Nova tela:** método no controlador da área + linha em `Http/Router.php` (com a permissão) + item em
  `View/Menu.php` se for de menu. Escrita sempre por `$this->a->act(...)` (RBAC, mensagem e auditoria).
- **Tudo escapado** com `View::h()`; nada de HTML vindo do banco sem escape.
- Testes: `php tests/run.php backoffice` (o banco de teste é recriado).
