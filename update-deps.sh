#!/usr/bin/env bash
#
# Report the dependency drift Renovate (.github/renovate.json5) cannot see. Renovate opens the PRs for
# everything with a datasource - composer, the npm pin, the GitHub Actions, meson/ninja, gvsbuild,
# PHP_SDK_REF and the Debian job's composer.phar; this script only reports, and writes nothing:
#
#   phpdevel   PHP_DEVEL_PACKS in windows-build.yml (Windows devel pack per PHP minor) - bumped by hand
#   genstub    gen/gen_stub.php against the php-src copy of the installed PHP - re-vendored by hand
#
# Usage:
#   ./update-deps.sh                 report every section; exit 1 if anything is behind
#   ./update-deps.sh --only=genstub  one section (phpdevel,genstub)
#   ./update-deps.sh --skip=phpdevel everything but that section
#   ./update-deps.sh --help          this text
#
# Env: GENSTUB_PHP_CONFIG=/usr/bin/php-config8.5 (the php-src copy gen/gen_stub.php is compared with)
set -euo pipefail
cd "$(dirname "$0")"

ALL_SECTIONS="phpdevel genstub"
ONLY=""; SKIP=""
usage() { sed -n '2,/^set -/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; }
for arg in "$@"; do
    case "$arg" in
        -h|--help)  usage; exit 0 ;;
        --only=*)   ONLY="${arg#--only=}" ;;
        --skip=*)   SKIP="${arg#--skip=}" ;;
        *)          echo "update-deps.sh: unknown option '$arg' (see --help)" >&2; exit 2 ;;
    esac
done
for section in ${ONLY//,/ } ${SKIP//,/ }; do
    [[ " $ALL_SECTIONS " == *" $section "* ]] ||
        { echo "update-deps.sh: unknown section '$section' (sections: $ALL_SECTIONS)" >&2; exit 2; }
done
enabled() {  # enabled <section>
    if [[ -n "$ONLY" ]]; then [[ ",$ONLY," == *",$1,"* ]] || return 1; fi
    [[ ",$SKIP," == *",$1,"* ]] && return 1
    return 0
}

BLUE='\033[1;34m'; RED='\033[1;31m'; GREEN='\033[1;32m'; YELLOW='\033[1;33m'; NC='\033[0m'
step() { printf "\n${BLUE}=== %s ===${NC}\n" "$*"; }
fail() { printf "${RED}FAILED: %s${NC}\n" "$*" >&2; exit 1; }
ok()   { printf "  ${GREEN}%s${NC}\n" "$*"; }
note() { printf "  ${YELLOW}%s${NC}\n" "$*"; }

BEHIND=0        # something is out of date (the exit code)
TODO=()         # what the summary tells you to do by hand

behind() { BEHIND=1; }
todo() { TODO+=("$1"); }

# ---------------------------------------------------------------- PHP devel packs (Windows)
# PHP_DEVEL_PACKS pins the devel pack every php_gtk4.dll is built against by version and content. PHP keeps
# the ABI within a minor, so an older pack keeps working and a newer one is a choice, not a fix: reported
# with the hash windows.php.net lists for it (releases.json), to be copied into the table by hand.
if enabled phpdevel; then
    step "PHP devel packs (Windows, report only)"
    command -v jq >/dev/null || fail "jq is required (apt install jq)"
    command -v curl >/dev/null || fail "curl is required"
    recipe=.github/workflows/windows-build.yml
    releases=$(curl -fsSL https://downloads.php.net/~windows/releases/releases.json || true)
    pins=$(sed -n '/^[[:space:]]*PHP_DEVEL_PACKS:/,/^[[:space:]]*[A-Z_0-9]*:/s/^[[:space:]]*\([0-9][0-9.]*\) \(n\{0,1\}ts\) \([0-9.]*\) \([0-9a-f]\{64\}\)$/\1 \2 \3 \4/p' \
        "$recipe")
    [[ -n "$pins" ]] || fail "$recipe: no PHP_DEVEL_PACKS lines"
    if [[ -z "$releases" ]]; then
        note "could not reach windows.php.net; the devel pack pins stay as they are"
    elif ! jq -e 'type == "object"' <<<"$releases" >/dev/null 2>&1; then
        behind
        note "windows.php.net's releases.json is not JSON - the devel pack pins were NOT checked"
    else
        while read -r minor ts ver sha; do
            new=$(jq -r --arg m "$minor" --arg ts "$ts" '[.[$m] // {} | .version as $v | to_entries[]
                | select(.key | test("^" + $ts + "-vs[0-9]+-x64$"))
                | select(.value.devel_pack.sha256 | type == "string" and test("^[0-9a-f]{64}$"))
                | "\($v) \(.value.devel_pack.sha256)"] | first // empty' <<<"$releases") ||
                fail "jq could not read windows.php.net's releases.json (PHP $minor $ts)"
            if [[ -z "$new" ]]; then
                behind
                note "PHP $minor $ts: no x64 devel pack with a hash in windows.php.net's releases.json (pin: $ver)"
            elif [[ "$new" == "$ver $sha" ]]; then
                ok "PHP $minor $ts $ver (newest)"
            else
                behind
                printf '  PHP %s %s: %s %s -> %s\n' "$minor" "$ts" "$ver" "$sha" "$new"
                todo "PHP_DEVEL_PACKS in windows-build.yml: $minor $ts $new   # then push and let windows.yml prove it"
            fi
        done <<<"$pins"
    fi
fi

# ---------------------------------------------------------------- vendored gen/gen_stub.php
# gen/gen_stub.php is php-src's build/gen_stub.php plus local lines fenced by `// php-gtk4 begin` and
# `// php-gtk4 end` (the licence header, the initPhpParser() patch that uses composer's nikic/php-parser -
# gen/README.md). Without those it must equal the php-src copy line for line: anything else means upstream
# has moved (or the patch spread past its fences) and the file wants re-vendoring.
# It follows the 8.5 floor, not the PHP the scripts default to: a newer generator can emit arginfo the
# floor does not compile, so it is compared against 8.5's copy (GENSTUB_PHP_CONFIG to change that, or
# GENSTUB_UPSTREAM for a copy of build/gen_stub.php elsewhere).
if enabled genstub; then
    step "gen/gen_stub.php (vendored from php-src)"
    sys=${GENSTUB_UPSTREAM:-}
    if [[ -z "$sys" ]]; then
        api=$("${GENSTUB_PHP_CONFIG:-/usr/bin/php-config8.5}" --phpapi 2>/dev/null || true)
        sys="/usr/lib/php/${api}/build/gen_stub.php"
    fi
    if [[ ! -f "$sys" ]]; then
        if [[ -n ${GENSTUB_UPSTREAM:-} ]]; then behind; note "GENSTUB_UPSTREAM=$sys is no file"
        else note "no php-src copy at $sys (install php8.5-dev, the floor, to compare)"; fi
    else
        rc=0; drift=$(diff -u "$sys" <(sed '/^ *\/\/ php-gtk4 begin/,/^ *\/\/ php-gtk4 end/d' gen/gen_stub.php)) || rc=$?
        if [[ $rc -gt 1 ]]; then
            behind
            note "could not compare $sys with gen/gen_stub.php (diff exit $rc, see above)"
        elif [[ -n "$drift" ]]; then
            behind
            note "$sys differs from gen/gen_stub.php outside its php-gtk4 fences:"
            sed -n '3,40p' <<<"$drift"
            lines=$(wc -l <<<"$drift")
            [[ $lines -le 40 ]] || echo "  ... and $((lines - 40)) more lines"
            todo "re-vendor gen/gen_stub.php: copy $sys, re-apply the fenced php-gtk4 blocks (gen/README.md), then ./ci.sh --only=stubs"
        else
            ok "in sync with $sys (only the fenced php-gtk4 lines differ)"
        fi
    fi
fi

# ---------------------------------------------------------------- summary
step "summary"
if [[ ${#TODO[@]} -gt 0 ]]; then
    printf '  next:\n'
    printf '%s\n' "${TODO[@]}" | awk '!seen[$0]++' | sed 's/^/    /'
fi
[[ $BEHIND -eq 0 ]] || { note "something is behind"; exit 1; }
ok "nothing is behind"
