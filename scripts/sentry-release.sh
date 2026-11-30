#!/bin/bash
# Sentry release and deploy tracking for TrackFlow (org dmytro-3h, project trackflow).
# Called by deploy.sh on the server, in the deployment checkout:
#   scripts/sentry-release.sh write              write .sentry-release (trackflow@<short sha>); no API calls.
#                                                config/sentry.php reads it, so backend events carry the release.
#   scripts/sentry-release.sh release [env]      create the release, attach commits, finalize, record the deploy
#   scripts/sentry-release.sh version            print the release name
# DRY_RUN=1 prints the sentry-cli commands instead of running them (no API calls, token never printed).
# `release` needs sentry-cli and SENTRY_AUTH_TOKEN, read from the project's .env (the last
# SENTRY_AUTH_TOKEN= line; the file is never sourced). A non-empty SENTRY_AUTH_TOKEN in the
# environment overrides it. SENTRY_ENV_FILE overrides the .env path (used for testing).
# If either is missing, `release` prints a clear error and exits 1; deploy.sh reports that
# without aborting, because the app is already live by then. `write` needs neither.
set -uo pipefail

ROOT="$(cd -- "$(dirname -- "$0")/.." && pwd)"
SHA="$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || true)"
VERSION="trackflow@${SHA:0:7}"
export SENTRY_ORG="${SENTRY_ORG:-dmytro-3h}"
PROJECT="${SENTRY_PROJECT:-trackflow}"
GITHUB_REPO="${SENTRY_GITHUB_REPO:-KovalenkoDmytro/TrackFlow}"
ENVIRONMENT="${2:-${SENTRY_ENVIRONMENT:-production}}"
DRY_RUN="${DRY_RUN:-0}"

ENV_FILE="${SENTRY_ENV_FILE:-$ROOT/.env}"

warn() { echo "⚠️  Sentry: $*; skipping (the deploy continues)." >&2; }
fail() { echo "❌ Sentry: $*" >&2; exit 1; }

# Prints the token from $ENV_FILE (last SENTRY_AUTH_TOKEN= line, one layer of quotes, CR and
# surrounding whitespace stripped). Prints nothing for a missing file/key, empty or placeholder.
read_env_token() {
  [ -f "$ENV_FILE" ] || return 0
  local v
  v="$(grep -E '^[[:space:]]*SENTRY_AUTH_TOKEN[[:space:]]*=' "$ENV_FILE" | tail -n 1 | cut -d '=' -f2- | tr -d '\r')"
  v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"
  case "$v" in \"*\") v="${v#\"}"; v="${v%\"}" ;; \'*\') v="${v#\'}"; v="${v%\'}" ;; esac
  v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"
  [ "$v" = "your-token-here" ] && v=""
  printf '%s' "$v"
}

if [ -z "$SHA" ]; then
  warn "not a git checkout ($ROOT)"
  exit 0
fi

# Non-interactive bash may lack the usual install dirs on PATH.
for d in /opt/homebrew/bin /usr/local/bin "$HOME/.local/bin"; do
  case ":$PATH:" in *":$d:"*) ;; *) [ -d "$d" ] && PATH="$d:$PATH" ;; esac
done
export PATH
if [ -z "${SENTRY_AUTH_TOKEN:-}" ]; then
  SENTRY_AUTH_TOKEN="$(read_env_token)"
fi
export SENTRY_AUTH_TOKEN

case "${1:-}" in
  version) echo "$VERSION"; exit 0 ;;
  write)
    if [ "$DRY_RUN" = 1 ]; then
      echo "[dry-run] would write $VERSION to $ROOT/.sentry-release"
    else
      printf '%s\n' "$VERSION" > "$ROOT/.sentry-release" || { warn "could not write .sentry-release"; exit 0; }
      echo "Sentry: release marker $VERSION written to .sentry-release"
    fi
    exit 0 ;;
  release) ;;
  *) echo "Usage: $0 write | release [environment] | version" >&2; exit 2 ;;
esac

# Runs sentry-cli, or prints the command in DRY_RUN mode. The token is passed via the
# environment only, so it never appears in argv or in the printed command.
sc() {
  if [ "$DRY_RUN" = 1 ]; then
    echo "[dry-run] SENTRY_ORG=$SENTRY_ORG sentry-cli $*"
    return 0
  fi
  sentry-cli "$@"
}

if [ "$DRY_RUN" != 1 ]; then
  command -v sentry-cli >/dev/null 2>&1 \
    || fail "sentry-cli is not installed. Install it with: curl -sL https://sentry.io/get-cli/ | INSTALL_DIR=\"\$HOME/.local/bin\" bash"
  [ -n "$SENTRY_AUTH_TOKEN" ] || fail "SENTRY_AUTH_TOKEN not found in $ENV_FILE"
else
  command -v sentry-cli >/dev/null 2>&1 && cli=found || cli=missing
  [ -n "$SENTRY_AUTH_TOKEN" ] && tok=found || tok="missing (not found in $ENV_FILE)"
  echo "[dry-run] sentry-cli: $cli, token: $tok, release: $VERSION, environment: $ENVIRONMENT"
fi

echo "Sentry: release $VERSION ($ENVIRONMENT)"
sc releases new -p "$PROJECT" "$VERSION" || fail "could not create release $VERSION"
sc releases set-commits "$VERSION" --auto --ignore-missing \
  || sc releases set-commits "$VERSION" --commit "$GITHUB_REPO@$SHA" --ignore-missing \
  || sc releases set-commits "$VERSION" --local --ignore-missing \
  || warn "could not attach commits"
sc releases finalize "$VERSION" || fail "could not finalize release $VERSION"
sc releases deploys "$VERSION" new -e "$ENVIRONMENT" || fail "could not record the deploy for $VERSION"
exit 0
