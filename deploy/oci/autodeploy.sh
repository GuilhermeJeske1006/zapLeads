#!/usr/bin/env bash
# Runs on the VM every minute (systemd timer zapleads-autodeploy, installed by `deploy.sh <host> autodeploy`):
# when the branch on GitHub moves, deploys that commit exactly like `deploy.sh code` does (sync, build,
# up, migrate). Quiet when nothing changed. A commit whose deploy failed is not retried until the
# branch moves again (or the marker /opt/zapleads/.autodeploy-failed is removed).
#
# Settings in /opt/zapleads/autodeploy.conf: REPO_URL, BRANCH. A private repo needs a read-only
# deploy key on GitHub and an SSH REPO_URL.
#
# The whole body is one function, parsed before it runs: the sync below rewrites this very file.
main() {
    set -euo pipefail
    local base=/opt/zapleads mirror=/opt/zapleads/repo.git
    local deployed="$base/.autodeploy-sha" failed="$base/.autodeploy-failed"
    # shellcheck disable=SC1091
    . "$base/autodeploy.conf"
    local branch=${BRANCH:-main}

    exec 9>"$base/.deploy.lock"
    flock -n 9 || return 0

    [ -d "$mirror" ] || git clone --quiet --bare "$REPO_URL" "$mirror"
    git --git-dir="$mirror" fetch --quiet --prune "$REPO_URL" "+refs/heads/$branch:refs/heads/$branch"
    local sha
    sha="$(git --git-dir="$mirror" rev-parse "refs/heads/$branch")"
    [ "$sha" = "$(cat "$deployed" 2>/dev/null)" ] && return 0
    [ "$sha" = "$(cat "$failed" 2>/dev/null)" ] && return 0

    exec >>"$base/autodeploy.log" 2>&1
    echo "== $(date -u +%FT%TZ) deploying $branch ${sha:0:7}"
    if deploy "$sha"; then
        echo "$sha" > "$deployed"
        rm -f "$failed"
        echo "== $(date -u +%FT%TZ) deployed ${sha:0:7}"
    else
        echo "$sha" > "$failed"
        echo "== $(date -u +%FT%TZ) FAILED ${sha:0:7} (kept running: the previous containers, or whatever came up)"
        return 1
    fi
}

# Called as an `if` condition, where `set -e` does not apply: every step checks its own status.
deploy() (
    local sha=$1 src
    src="$(mktemp -d)" || return 1
    trap 'rm -rf "$src"' EXIT
    git --git-dir=/opt/zapleads/repo.git archive "$sha" | tar -x -C "$src" || return 1
    echo "${sha:0:7}" > "$src/REVISION"
    rsync -a --delete --exclude-from="$src/deploy/oci/rsync-excludes.txt" "$src/" /opt/zapleads/app/ || return 1

    cd /opt/zapleads/app || return 1
    # shellcheck disable=SC1091
    . deploy/oci/sizing.sh || return 1
    local dc=(docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env)
    "${dc[@]}" build --pull || return 1
    "${dc[@]}" up -d --remove-orphans || return 1
    "${dc[@]}" exec -T app php artisan migrate --force || return 1
    "${dc[@]}" exec -T app php artisan storage:link >/dev/null 2>&1 || true
)

main "$@"
exit $?
