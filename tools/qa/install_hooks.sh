#!/bin/sh
# Instala (uma vez por clone) os hooks do Git que mantêm o QA local atualizado após
# commit, merge/pull, troca de branch e rebase. Preserva os hooks existentes (Git LFS).
#   sh tools/qa/install_hooks.sh
root=$(git rev-parse --show-toplevel) || exit 1
hooks=$(git rev-parse --git-path hooks)
marker="# terrabela-qa-sync"
for hook in post-commit post-merge post-checkout post-rewrite; do
    file="$hooks/$hook"
    [ -f "$file" ] || printf '#!/bin/sh\n' > "$file"
    if ! grep -q "$marker" "$file"; then
        # Antes do LFS (que encerra o script com o código dele); a sincronização nunca falha o Git.
        tmp="$file.tmp"
        head -n 1 "$file" > "$tmp"
        printf '%s\nsh "$(git rev-parse --show-toplevel)/tools/qa/sync_qa.sh" || true\n' "$marker" >> "$tmp"
        tail -n +2 "$file" >> "$tmp"
        mv "$tmp" "$file"
    fi
    chmod +x "$file"
done
echo "Hooks do QA instalados em $hooks"
