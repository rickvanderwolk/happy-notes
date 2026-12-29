#!/bin/bash

# Updates only the packages with a security advisory, in composer.lock and package-lock.json.
# A fix has to be WAIT_DAYS old, so a compromised release is usually pulled before it lands here.
# High, critical and unrated advisories do not wait when there is no older fix.
# Results go to GITHUB_OUTPUT: unresolved=true when an advisory has no fix within the version
# ranges, or an urgent one is left. An advisory that only waits is reported as a notice.

set -euo pipefail

WAIT_DAYS="${WAIT_DAYS:-3}"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/audit-fix.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
UNRESOLVED=false

composer update --help | grep -q -- --no-cooldown || { echo "::error::Composer 2.11 or newer is needed for the waiting time."; exit 1; }
BEFORE=$(php -r 'echo gmdate("Y-m-d\TH:i:s\Z", time() - 86400 * (int) $argv[1]);' "$WAIT_DAYS")

# Prints "<package> urgent|normal" per vulnerable package.
composer_vulnerable() {
    composer audit --locked --no-dev --format=json > "$WORK/composer.json" 2> "$WORK/composer.err" || true
    jq -e 'has("advisories")' "$WORK/composer.json" > /dev/null || { cat "$WORK/composer.err" >&2; return 1; }
    jq -r '.advisories | if type == "object" then to_entries[] else empty end
        | .key + " " + (if all(.value[]; .severity == "low" or .severity == "medium") then "normal" else "urgent" end)' "$WORK/composer.json"
}

npm_vulnerable() {
    npm audit --json > "$WORK/npm.json" 2> "$WORK/npm.err" || true
    jq -e 'has("vulnerabilities")' "$WORK/npm.json" > /dev/null || { cat "$WORK/npm.json" "$WORK/npm.err" >&2; return 1; }
    jq -r '.vulnerabilities[] | .name + " "
        + (if .severity == "info" or .severity == "low" or .severity == "moderate" then "normal" else "urgent" end)' "$WORK/npm.json"
}

# The waiting time also holds back recent versions that are already locked, which would replace
# them with older ones.
composer_downgraded() {
    php -r '
        $read = fn ($file) => array_column(json_decode(file_get_contents($file), true)["packages"], "version", "name");
        $old = $read($argv[1]);
        foreach ($read($argv[2]) as $name => $version) {
            if (isset($old[$name]) && version_compare(ltrim($version, "v"), ltrim($old[$name], "v"), "<")) exit(0);
        }
        exit(1);
    ' "$1" "$2"
}

npm_downgraded() {
    php -r '
        $read = fn ($file) => array_map(fn ($package) => $package["version"] ?? "", json_decode(file_get_contents($file), true)["packages"]);
        $old = $read($argv[1]);
        foreach ($read($argv[2]) as $path => $version) {
            if (isset($old[$path]) && version_compare($version, $old[$path], "<")) exit(0);
        }
        exit(1);
    ' "$1" "$2"
}

# Tries the package alone first: Composer refuses vulnerable versions, so updating the dependencies
# as well would also pull in fixes that still have to wait.
composer_fix() {
    local package="$1" period="$2" with
    cp composer.lock "$WORK/composer.lock"
    for with in "" --with-all-dependencies; do
        if COMPOSER_POLICY_COOLDOWN_PERIOD="$period" composer update "$package" $with --minimal-changes \
            --no-install --no-scripts --no-plugins --no-interaction --no-progress > "$WORK/update.log" 2>&1 \
            && { [ "$period" = 0 ] || ! composer_downgraded "$WORK/composer.lock" composer.lock; } \
            && ! grep -q "^$package " <<< "$(composer_vulnerable)"; then
            return 0
        fi
        cp "$WORK/composer.lock" composer.lock
    done
}

npm_fix_waiting() {
    cp package-lock.json "$WORK/package-lock.json"
    npm audit fix --package-lock-only --ignore-scripts "--before=$BEFORE" > "$WORK/update.log" 2>&1 || true
    if npm_downgraded "$WORK/package-lock.json" package-lock.json; then
        cp "$WORK/package-lock.json" package-lock.json
    fi
}

fix_now() {
    local package level names=()
    while read -r package level; do
        if [ "$1" = composer ]; then
            composer_fix "$package" 0 < /dev/null
        else
            names+=("$package")
        fi
    done <<< "$2"
    [ "$1" = composer ] || npm update "${names[@]}" --package-lock-only --ignore-scripts > "$WORK/update.log" 2>&1 || true
}

handle() {
    local tool="$1" lock="$2" left urgent stuck package level
    left=$("${tool}_vulnerable")
    [ -n "$left" ] || { echo "$tool: no advisories."; return 0; }
    printf '%s advisories:\n%s\n' "$tool" "$left"

    if [ "$tool" = composer ]; then
        while read -r package level; do
            composer_fix "$package" "$WAIT_DAYS days" < /dev/null
        done <<< "$left"
    else
        npm_fix_waiting
    fi

    left=$("${tool}_vulnerable")
    urgent=$(grep ' urgent$' <<< "$left" || true)
    if [ -n "$urgent" ]; then
        echo "$tool: no older fix for an urgent advisory, updating without waiting."
        fix_now "$tool" "$urgent"
        left=$("${tool}_vulnerable")
    fi
    [ -n "$left" ] || return 0

    cp "$lock" "$WORK/keep.lock"
    fix_now "$tool" "$left"
    stuck=$("${tool}_vulnerable")
    cp "$WORK/keep.lock" "$lock"

    while read -r package level; do
        if [ "$level" = urgent ] || grep -q "^$package " <<< "$stuck"; then
            echo "::error::$tool: no fix within the version ranges for $package ($level)."
            UNRESOLVED=true
        else
            echo "::notice::$tool: the fix for $package is less than $WAIT_DAYS days old and waits."
        fi
    done <<< "$left"
}

handle composer composer.lock
handle npm package-lock.json

echo "unresolved=$UNRESOLVED" >> "${GITHUB_OUTPUT:-/dev/null}"
