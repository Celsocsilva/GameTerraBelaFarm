#!/bin/sh
# Atualiza o QA local (XAMPP) com o que está na pasta de trabalho:
#   - backend  -> C:/xampp/htdocs/terrabelafarm_app (bin/local-deploy.php; nunca mexe nos .env*)
#   - site/    -> C:/xampp/htdocs/terrabelafarm
# As migrations pendentes são aplicadas sozinhas na primeira chamada à API (Ops\AutoMigrate).
#
# Chamado pelos hooks do Git (post-commit, post-merge, post-checkout, post-rewrite) instalados por
# tools/qa/install_hooks.sh, e pode ser rodado à mão: sh tools/qa/sync_qa.sh
# Variáveis: TBF_QA_APP, TBF_QA_SITE (pastas de destino), TBF_QA_SYNC=0 desliga.
[ "${TBF_QA_SYNC:-1}" = "0" ] && exit 0
root=$(git rev-parse --show-toplevel 2>/dev/null) || exit 0
app=${TBF_QA_APP:-C:/xampp/htdocs/terrabelafarm_app}
site=${TBF_QA_SITE:-C:/xampp/htdocs/terrabelafarm}
php_bin=$(command -v php || echo /c/xampp/php/php.exe)

if [ ! -d "$app" ]; then
    echo "[QA] $app não existe; QA não atualizado." >&2
    exit 0
fi
if ! (cd "$root/backend" && "$php_bin" bin/local-deploy.php "$app" >/dev/null); then
    echo "[QA] falha ao publicar o backend em $app" >&2
    exit 0
fi
if [ -d "$site" ]; then
    (cd "$root/site" && find . -type f ! -name .gdignore ! -name README.md | while read -r f; do
        mkdir -p "$site/$(dirname "$f")" && cp "$f" "$site/$f"
    done)
fi
echo "[QA] atualizado: $(git -C "$root" rev-parse --abbrev-ref HEAD)@$(git -C "$root" rev-parse --short HEAD) -> $app"
