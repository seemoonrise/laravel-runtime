#!/usr/bin/env bash
# Tests for bin/moonrise-worker: the 17 checks of spike/m0/docker/tests/worker-entrypoint.test.sh, ported to the
# entrypoint that starts `moonrise:work` (Horizon or queue:work in place), plus queue-work and the readiness marker.
# Since M3-D15 the preflight only checks retirement (the gate keeps an unprotected worker from popping), so
# MOONRISE_REQUIRE_PROTECTION is retired: its two checks now say the worker starts regardless.
# A fake `php` on PATH stands in for moonrise:work and moonrise:drain, so no Laravel app is needed. Like the real
# one, the fake drain loop exits once the worker's pid is gone. Runs on macOS bash 3.2 and Linux bash 5:
#   bash packages/runtime/tests/Shell/moonrise-worker.test.sh
set -uo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
entrypoint="$here/../../bin/moonrise-worker"
failures=0

new_sandbox() {
    sandbox="$(mktemp -d "${TMPDIR:-/tmp}/moonrise-worker-entrypoint.XXXXXX")"
    mkdir -p "$sandbox/bin"
    cat > "$sandbox/bin/php" <<'PHP'
#!/usr/bin/env bash
# Fake php: "artisan moonrise:work", "artisan moonrise:drain --once" and "artisan moonrise:drain".
log() { echo "$*" >> "$FAKE_LOG"; }
# The process group of a pid: ps where there is one, else /proc (the base image has no ps; pgid is field 5 of stat).
pgid_of() { ps -o pgid= -p "$1" 2>/dev/null | tr -d ' ' | grep . || cut -d' ' -f5 "/proc/$1/stat"; }
worker_alive() { kill -0 "$(cat "$MOONRISE_WORKER_PID_FILE" 2>/dev/null || echo 0)" 2>/dev/null; }

case "$2 ${3:-}" in
    "moonrise:work ")
        log "worker started kind=${MOONRISE_PROCESS_MANAGER:-horizon} entrypoint=${MOONRISE_WORKER_ENTRYPOINT:-unset} pid=$$ pgid=$(pgid_of $$)"
        [ -e "$MOONRISE_STATE_PATH/consumer-ready" ] && log "stale readiness marker seen"
        [ -e "$MOONRISE_STATE_PATH/gate.json" ] && log "stale gate state seen"
        [ -n "$(ls -A "$MOONRISE_STATE_PATH/want" 2>/dev/null)" ] && log "stale want seen"
        job_until=0
        [ -n "${FAKE_JOB_SECONDS:-}" ] && job_until=$((SECONDS + FAKE_JOB_SECONDS)) && log "job started"
        # Like queue:work: on SIGTERM it finishes the job in hand, then exits 0.
        trap 'log "worker got TERM"; [ -e "$MOONRISE_STATE_PATH/stop-requested" ] && log "the stop was recorded before the worker heard of it"; while [ "$SECONDS" -lt "$job_until" ]; do sleep 0.1; done; [ "$job_until" -gt 0 ] && log "job finished"; exit 0' TERM
        if [ -n "${FAKE_WORKER_EXIT:-}" ]; then sleep 0.5; exit "$FAKE_WORKER_EXIT"; fi
        while true; do sleep 0.1; done ;;
    "moonrise:drain --once")
        log "drain once"
        [ -n "${FAKE_ONCE_SECONDS:-}" ] && sleep "$FAKE_ONCE_SECONDS"
        exit "${FAKE_ONCE_EXIT:-0}" ;;
    "moonrise:drain ")
        # Like moonrise:drain: a SIGTERM to the loop itself is recorded as a stop asked for, and it carries on.
        trap 'log "drain got TERM"; : > "$MOONRISE_STATE_PATH/stop-requested"' TERM
        started=$SECONDS
        while ! worker_alive; do sleep 0.1; done
        while worker_alive; do
            if [ -n "${FAKE_RETIRE_AFTER:-}" ] && [ $((SECONDS - started)) -ge "$FAKE_RETIRE_AFTER" ]; then
                log "drain retiring"; kill -TERM "$(cat "$MOONRISE_WORKER_PID_FILE")"; FAKE_RETIRE_AFTER=""
            fi
            sleep 0.1
        done
        if [ -n "${FAKE_RETIRE_AFTER+set}" ] && grep -q "drain retiring" "$FAKE_LOG"; then exit 0; fi
        # Like moonrise:drain: the workers gone after a stop asked for is a clean stop; with none asked for, they died.
        if [ -e "$MOONRISE_STATE_PATH/stop-requested" ]; then log "drain saw a stop asked for"; exit 0; fi
        log "drain saw the worker exit"; exit 1 ;;
esac
PHP
    chmod +x "$sandbox/bin/php"
    export PATH="$sandbox/bin:$PATH"
    export FAKE_LOG="$sandbox/log"
    export MOONRISE_STATE_PATH="$sandbox/state"
    export MOONRISE_WORKER_PID_FILE="$sandbox/run/worker.pid"
    export MOONRISE_PREFLIGHT_RETRY_SECONDS=0
    unset FAKE_WORKER_EXIT FAKE_JOB_SECONDS FAKE_ONCE_SECONDS FAKE_ONCE_EXIT FAKE_RETIRE_AFTER MOONRISE_REQUIRE_PROTECTION MOONRISE_PROCESS_MANAGER MOONRISE_WORKER_ENTRYPOINT
    touch "$FAKE_LOG"
}

# Runs the entrypoint, but kills it and returns 124 after 20 s, so a regression fails a check instead of hanging.
run_entrypoint() {
    bash "$entrypoint" "$@" &
    local pid=$! ticks=0
    while kill -0 "$pid" 2>/dev/null && [ "$ticks" -lt 200 ]; do sleep 0.1; ticks=$((ticks + 1)); done
    if kill -0 "$pid" 2>/dev/null; then
        kill -TERM "$pid" 2>/dev/null
        pkill -f "$sandbox/bin/php" 2>/dev/null
        wait "$pid" 2>/dev/null
        return 124
    fi
    wait "$pid"
}

# Starts the entrypoint in the background, its stderr to $1 (or /dev/null), with job control on so SIGINT reaches it:
# a non-interactive shell's background jobs otherwise start with SIGINT ignored, which no trap can undo.
start_entrypoint() {
    set -m
    bash "$entrypoint" 2> "${1:-/dev/null}" &
    runner=$!
    set +m
}

# Waits for the started entrypoint and returns its status, or kills it and returns 124 after 20 s.
finish_entrypoint() {
    local ticks=0
    while kill -0 "$runner" 2>/dev/null && [ "$ticks" -lt 200 ]; do sleep 0.1; ticks=$((ticks + 1)); done
    if kill -0 "$runner" 2>/dev/null; then
        kill -KILL "$runner" 2>/dev/null
        pkill -f "$sandbox/bin/php" 2>/dev/null
        wait "$runner" 2>/dev/null
        return 124
    fi
    wait "$runner"
}

remove_sandbox() {
    case "${sandbox:?}" in
        "${TMPDIR:-/tmp}"/moonrise-worker-entrypoint.*) rm -rf -- "$sandbox" ;;
        *) echo "refusing to remove unexpected path: $sandbox" >&2 ;;
    esac
}

check() {
    local description="$1"; shift
    if "$@"; then echo "ok    $description"; else echo "FAIL  $description"; failures=$((failures + 1)); fi
}

log_has() { grep -q "$1" "$FAKE_LOG"; }

log_lacks() { ! grep -q "$1" "$FAKE_LOG"; }

line_of() { grep -n "$1" "$FAKE_LOG" | head -1 | cut -d: -f1; }

protection_comes_first() { [ -n "$(line_of 'drain once')" ] && [ "$(line_of 'drain once')" -lt "$(line_of 'worker started')" ]; }

worker_leads_its_group() {
    local line pid pgid
    line="$(grep 'worker started' "$FAKE_LOG" | head -1)"
    pid="${line#*pid=}"; pid="${pid%% *}"
    pgid="${line#*pgid=}"
    [ -n "$pid" ] && [ "$pid" = "$pgid" ]
}

test_a_retiring_task_exits_cleanly() {
    new_sandbox
    export FAKE_RETIRE_AFTER=1
    run_entrypoint; status=$?
    check "checks this release before the worker starts" protection_comes_first
    check "starts the worker as the leader of its own process group" worker_leads_its_group
    check "writes the worker's pid file" test -s "$MOONRISE_WORKER_PID_FILE"
    check "the drain loop's SIGTERM reaches the worker" log_has "worker got TERM"
    check "exits 0 once the drain loop retires the task" test "$status" -eq 0
    remove_sandbox
}

test_a_failed_first_check_still_starts_the_worker() {
    new_sandbox
    export FAKE_ONCE_EXIT=1 FAKE_RETIRE_AFTER=1
    run_entrypoint 2>/dev/null; status=$?
    check "starts the worker even when the first check fails" log_has "worker started"
    check "still exits 0 after a clean retirement" test "$status" -eq 0
    remove_sandbox
}

test_require_protection_is_retired() {
    new_sandbox
    export FAKE_ONCE_EXIT=1 MOONRISE_REQUIRE_PROTECTION=true FAKE_RETIRE_AFTER=1
    run_entrypoint 2>/dev/null; status=$?
    check "MOONRISE_REQUIRE_PROTECTION no longer stops the worker (the gate keeps it from popping unprotected)" log_has "worker started"
    check "and the task retires normally" test "$status" -eq 0
    remove_sandbox
}

test_a_release_that_is_already_retired_never_starts_the_worker() {
    new_sandbox
    export FAKE_ONCE_EXIT=3
    run_entrypoint 2>/dev/null; status=$?
    check "an already-retired release does not start the worker" log_lacks "worker started"
    check "and exits cleanly" test "$status" -eq 0
    remove_sandbox
}

test_a_failed_preflight_is_retried_before_giving_up() {
    new_sandbox
    export FAKE_ONCE_EXIT=1 FAKE_RETIRE_AFTER=1
    run_entrypoint 2>/dev/null
    check "tries the check three times" test "$(grep -c 'drain once' "$FAKE_LOG")" -eq 3
    remove_sandbox
}

test_a_worker_crash_takes_the_task_down() {
    new_sandbox
    export FAKE_WORKER_EXIT=3
    started=$SECONDS
    run_entrypoint; status=$?
    check "exits 1 when the worker dies on its own while serving" test "$status" -eq 1
    check "the drain loop noticed the worker was gone" log_has "drain saw the worker exit"
    check "exits promptly" test $((SECONDS - started)) -lt 10
    remove_sandbox
}

test_ecs_stopping_the_task_reaches_the_worker() {
    new_sandbox
    start_entrypoint "$sandbox/stderr"
    sleep 1.5
    kill -TERM "$runner"
    started=$SECONDS
    finish_entrypoint; status=$?
    check "forwards SIGTERM to the worker" log_has "worker got TERM"
    check "exits promptly after SIGTERM" test $((SECONDS - started)) -lt 10
    check "a stop ECS asked for while idle exits 0, not the code for a dead worker" test "$status" -eq 0
    check "the drain loop knew the stop was asked for" log_has "drain saw a stop asked for"
    check "and says so" grep -q "asked to stop (SIGTERM); passing it on to the worker" "$sandbox/stderr"
    check "the stop was recorded before the worker heard of it" log_has "the stop was recorded before the worker heard of it"
    check "and the end says how it stopped" grep -q "stopped as asked" "$sandbox/stderr"
    remove_sandbox
}

test_sigint_is_a_stop_asked_for_too() {
    new_sandbox
    start_entrypoint "$sandbox/stderr"
    sleep 1.5
    kill -INT "$runner"
    finish_entrypoint; status=$?
    check "SIGINT to the entrypoint is a clean stop as well" test "$status" -eq 0
    check "and says which signal" grep -q "asked to stop (SIGINT)" "$sandbox/stderr"
    remove_sandbox
}

test_a_stop_asked_for_while_a_job_runs_lets_it_finish() {
    new_sandbox
    export FAKE_JOB_SECONDS=3
    start_entrypoint
    sleep 1.5
    kill -TERM "$runner"
    finish_entrypoint; status=$?
    check "the job in hand finishes after SIGTERM" log_has "job finished"
    check "after the stop reached the worker" test "$(line_of 'worker got TERM')" -lt "$(line_of 'job finished')"
    check "then the task exits 0" test "$status" -eq 0
    remove_sandbox
}

test_a_stop_asked_for_during_the_preflight_never_starts_the_worker() {
    new_sandbox
    export FAKE_ONCE_SECONDS=2
    start_entrypoint "$sandbox/stderr"
    sleep 1
    kill -TERM "$runner"
    finish_entrypoint; status=$?
    check "a stop during the preflight is not lost: the worker never starts" log_lacks "worker started"
    check "and says no worker was running to pass it on to" grep -q "asked to stop (SIGTERM); no worker yet" "$sandbox/stderr"
    check "and the task exits 0" test "$status" -eq 0
    check "saying why" grep -q "asked to stop before the worker started" "$sandbox/stderr"
    remove_sandbox
}

test_a_failed_preflight_is_not_retried_once_a_stop_is_asked_for() {
    new_sandbox
    export FAKE_ONCE_EXIT=1 FAKE_ONCE_SECONDS=1 MOONRISE_PREFLIGHT_RETRY_SECONDS=2
    start_entrypoint
    sleep 0.5
    kill -TERM "$runner"
    finish_entrypoint; status=$?
    check "a stop during a failing preflight ends its retries" test "$(grep -c 'drain once' "$FAKE_LOG")" -eq 1
    check "and the task exits 0 without a worker" test "$status" -eq 0
    remove_sandbox
}

test_a_stop_during_the_preflights_retry_wait_runs_no_further_preflight() {
    new_sandbox
    export FAKE_ONCE_EXIT=1 MOONRISE_PREFLIGHT_RETRY_SECONDS=3
    start_entrypoint
    sleep 1
    kill -TERM "$runner"
    finish_entrypoint; status=$?
    check "a stop during the retry wait runs no further preflight" test "$(grep -c 'drain once' "$FAKE_LOG")" -eq 1
    check "and the task exits 0 without a worker" test "$status" -eq 0
    remove_sandbox
}

test_a_stop_that_cannot_be_recorded_says_so() {
    if [ "$(id -u)" -eq 0 ]; then echo "skip  a stop that cannot be recorded (root ignores the read-only state directory)"; return; fi
    new_sandbox
    start_entrypoint "$sandbox/stderr"
    sleep 1.5
    chmod a-w "$MOONRISE_STATE_PATH"
    kill -TERM "$runner"
    finish_entrypoint; status=$?
    chmod u+w "$MOONRISE_STATE_PATH"
    check "a marker that cannot be written is said" grep -q "could not record the stop" "$sandbox/stderr"
    check "and the worker's exit then reads as a failure, as it says" test "$status" -eq 1
    remove_sandbox
}

test_a_stop_left_by_an_earlier_worker_does_not_count() {
    new_sandbox
    export FAKE_WORKER_EXIT=3
    mkdir -p "$MOONRISE_STATE_PATH" && touch "$MOONRISE_STATE_PATH/stop-requested"
    run_entrypoint; status=$?
    check "a stop recorded by an earlier worker is cleared, so a crash still exits 1" test "$status" -eq 1
    remove_sandbox
}

test_a_queue_work_task_runs_the_queue_work_kind() {
    new_sandbox
    export MOONRISE_PROCESS_MANAGER=queue-work FAKE_RETIRE_AFTER=1
    run_entrypoint; status=$?
    check "a queue-work task starts moonrise:work as queue-work" log_has "worker started kind=queue-work"
    check "and retires like a Horizon task" test "$status" -eq 0
    remove_sandbox
}

test_the_worker_knows_it_runs_under_the_entrypoint() {
    new_sandbox
    export FAKE_RETIRE_AFTER=1
    run_entrypoint
    check "the worker sees MOONRISE_WORKER_ENTRYPOINT=1" log_has "entrypoint=1"
    remove_sandbox
}

test_a_stale_readiness_marker_is_cleared_before_the_worker_starts() {
    new_sandbox
    export FAKE_RETIRE_AFTER=1
    mkdir -p "$MOONRISE_STATE_PATH" && touch "$MOONRISE_STATE_PATH/consumer-ready"
    run_entrypoint
    check "a readiness marker from a previous worker does not count" log_lacks "stale readiness marker seen"
    remove_sandbox
}

test_stale_gate_state_is_cleared_before_the_worker_starts() {
    new_sandbox
    export FAKE_RETIRE_AFTER=1
    mkdir -p "$MOONRISE_STATE_PATH/want" && echo '{"protectedUntil": 9999999999}' > "$MOONRISE_STATE_PATH/gate.json" && touch "$MOONRISE_STATE_PATH/want/123"
    run_entrypoint
    check "protection recorded by an earlier worker does not count" log_lacks "stale gate state seen"
    check "nor do its wants" log_lacks "stale want seen"
    remove_sandbox
}

test_a_retiring_task_exits_cleanly
test_a_failed_first_check_still_starts_the_worker
test_require_protection_is_retired
test_a_release_that_is_already_retired_never_starts_the_worker
test_a_failed_preflight_is_retried_before_giving_up
test_a_worker_crash_takes_the_task_down
test_ecs_stopping_the_task_reaches_the_worker
test_sigint_is_a_stop_asked_for_too
test_a_stop_asked_for_while_a_job_runs_lets_it_finish
test_a_stop_left_by_an_earlier_worker_does_not_count
test_a_stop_asked_for_during_the_preflight_never_starts_the_worker
test_a_failed_preflight_is_not_retried_once_a_stop_is_asked_for
test_a_stop_during_the_preflights_retry_wait_runs_no_further_preflight
test_a_stop_that_cannot_be_recorded_says_so
test_a_queue_work_task_runs_the_queue_work_kind
test_the_worker_knows_it_runs_under_the_entrypoint
test_a_stale_readiness_marker_is_cleared_before_the_worker_starts
test_stale_gate_state_is_cleared_before_the_worker_starts

echo
if [ "$failures" -eq 0 ]; then echo "all passed"; else echo "$failures failed"; exit 1; fi
