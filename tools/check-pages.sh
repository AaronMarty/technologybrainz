#!/usr/bin/env bash
# Opens every page of a running site, and checks that private files stay private.
# Usage: tools/check-pages.sh http://127.0.0.1:4500        a copy for testing
#        tools/check-pages.sh https://technologybrainz.com live
set -uo pipefail

site="${1%/}"
live="${2:-}"
root="$(cd "$(dirname "$0")/.." && pwd)"
failed=0
count=0

fail() { echo "FAIL $1"; failed=1; }
status() { curl -s -o /dev/null --max-time 20 --retry 3 --retry-delay 2 --retry-connrefused -w '%{http_code}' "$1"; }

while IFS= read -r file; do
  page="${file#"$root"}"
  page="${page%index.html}"
  page="${page%.html}"
  count=$((count + 1))
  if ! html="$(curl -fsS --max-time 20 --retry 3 --retry-delay 2 --retry-all-errors "$site$page")"; then
    fail "$page did not load"
  elif [[ "$html" != *"</html>"* || "$html" != *"<h1"* ]]; then
    fail "$page is not complete"
  fi
done < <(find "$root" -name '*.html' -not -path '*/node_modules/*' | sort)
echo "$count pages checked"

for private in config.php includes/db.php .git/HEAD; do
  code="$(status "$site/$private")"
  [[ "$code" == 403 || "$code" == 404 ]] || fail "/$private answers $code, but nobody may open it"
done

# The sign-in page needs PHP and config.php. It says "locked" when the settings are empty.
if ! login="$(curl -fsS --max-time 20 --retry 3 --retry-delay 2 "$site/admin/login.php")" || [[ "$login" != *"Sign in"* ]]; then
  fail "/admin/ does not work"
elif [[ -n "$live" && "$login" == *"panel is locked"* ]]; then
  fail "/admin/ is locked: config.php on the server has lost its settings"
fi

if [[ -n "$live" ]]; then
  [[ "$(status "${site/https:/http:}/about")" == 301 ]] || fail "http:// does not lead to https://"
fi

[[ $count -gt 0 && $failed -eq 0 ]]
