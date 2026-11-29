#!/usr/bin/env bash
# Runs the runtime package's whole suite against both framework lines it supports, each in a throwaway copy, so
# this checkout's vendor/ and composer.lock are never touched:
#   laravel-12         laravel/framework 12.47.* (an app's older pin), orchestra/testbench ^10, laravel/horizon 5.41.0
#   laravel-12-latest  the newest laravel/framework 12.x, orchestra/testbench ^10, laravel/horizon ^5.50 (Horizon
#                      5.41.0's horizon:work fails on Laravel 12.70: "The stop-when-empty-for option does not exist")
#   laravel-13         this package's composer.lock: laravel/framework 13.38, orchestra/testbench 11, laravel/horizon 5.50.1
# Laravel 12.47 has published security advisories (fixed by 12.69), so Composer refuses it by default; the laravel-12
# copy turns block-insecure off for itself only, because proving the package on that exact version is the point.
# Usage: packages/runtime/bin/test-matrix.sh [laravel-12] [laravel-12-latest] [laravel-13]   (no argument: all three)
# MOONRISE_MATRIX_KEEP=1 keeps the copies for inspection. MOONRISE_MATRIX_PROCESSES=N caps paratest's processes (all
# CPUs by default). MOONRISE_MATRIX_TESTS="<path> <path>" runs only those tests, each path relative to the package.
# Needs composer, rsync, and network or a warm Composer cache.
set -uo pipefail

package_dir="$(cd "$(dirname "$0")/.." && pwd)"
legs=("$@")
[ "${#legs[@]}" -eq 0 ] && legs=(laravel-12 laravel-12-latest laravel-13)
processes="${MOONRISE_MATRIX_PROCESSES:-$(sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null || echo 4)}"
summary=()
failed=0

# The whole suite, or only the paths MOONRISE_MATRIX_TESTS names (space-separated), one paratest run each.
run_tests() {
    local copy="$1" status=0 path
    if [ -z "${MOONRISE_MATRIX_TESTS:-}" ]; then
        (cd "$copy" && vendor/bin/paratest --processes="$processes")
        return
    fi
    local -a paths
    read -r -a paths <<< "$MOONRISE_MATRIX_TESTS"
    if [ "${#paths[@]}" -eq 0 ]; then
        echo "MOONRISE_MATRIX_TESTS names no paths" >&2
        return 2
    fi
    for path in "${paths[@]}"; do
        (cd "$copy" && vendor/bin/paratest --processes="$processes" "$path") || status=1
    done
    return "$status"
}

remove_copy() {
    local copy="${1:?}"
    case "$copy" in
        "${TMPDIR:-/tmp}"/moonrise-matrix.*|/tmp/moonrise-matrix.*) rm -rf -- "$copy" ;;
        *) echo "refusing to remove unexpected path: $copy" >&2 ;;
    esac
}

install_laravel_12() {
    composer require --dev --no-update --no-interaction \
        "laravel/framework:$1" "orchestra/testbench:^10.0" "laravel/horizon:$2" >/dev/null &&
    composer update --no-interaction --no-progress --prefer-dist --with-all-dependencies
}

install_leg() {
    case "$1" in
        laravel-12)
            composer config audit.block-insecure false &&
            install_laravel_12 "12.47.*" "5.41.0" ;;
        laravel-12-latest)
            install_laravel_12 "^12.69" "^5.50" ;;
        laravel-13)
            composer install --no-interaction --no-progress --prefer-dist ;;
        *)
            echo "unknown leg: $1 (expected laravel-12, laravel-12-latest or laravel-13)" >&2
            return 2 ;;
    esac
}

versions() {
    composer show --no-interaction 2>/dev/null |
        grep -E '^(laravel/framework|laravel/horizon|orchestra/testbench|phpunit/phpunit) ' |
        awk '{ printf "%s %s  ", $1, $2 }'
}

run_leg() {
    local leg="$1" copy status
    copy="$(mktemp -d "${TMPDIR:-/tmp}/moonrise-matrix.XXXXXX")"
    echo "=== $leg in $copy"

    rsync -a --exclude vendor --exclude .phpunit.cache --exclude .phpunit.result.cache "$package_dir/" "$copy/"

    if ! (cd "$copy" && install_leg "$leg" 2>&1 | tail -3); then
        summary+=("$leg: install FAILED")
        failed=1
        [ "${MOONRISE_MATRIX_KEEP:-0}" = "1" ] || remove_copy "$copy"
        return
    fi

    local installed
    installed="$(cd "$copy" && versions)"
    echo "    $installed"

    run_tests "$copy"
    status=$?

    summary+=("$leg: $([ "$status" -eq 0 ] && echo passed || echo FAILED)  ($installed)")
    [ "$status" -ne 0 ] && failed=1

    [ "${MOONRISE_MATRIX_KEEP:-0}" = "1" ] || remove_copy "$copy"
}

for leg in "${legs[@]}"; do
    run_leg "$leg"
done

echo
printf '%s\n' "${summary[@]}"
exit "$failed"
