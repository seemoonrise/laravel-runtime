#!/usr/bin/env bash
# The Lambda path of moonrise-env, locally (M3 Task 2): the unchanged M0 Lambda image plus the new ENTRYPOINT, invoked
# through the Lambda Runtime Interface Emulator that Bref's image ships (/usr/local/bin/aws-lambda-rie). SSM is the
# fake AWS server (tests/Support/FakeAws), so no real account is touched. Checks that PHP sees the merged variable and
# a bref-ssm: secret Bref resolved itself, that moonrise-env read the bundle with the function's role variables, and
# that no canary reaches the logs. Needs docker (arm64) and network for the base images.
# Run from anywhere: bash packages/runtime/tests/Lambda/lambda-rie.test.sh
set -uo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
package="$(cd "$here/../.." && pwd)"
repo="$(cd "$package/../.." && pwd)"
base_image="moonrise-runtime-test/lambda-m0:local"
image="moonrise-runtime-test/lambda:local"
# MOONRISE_LAMBDA_TEST_WITHOUT_ENTRYPOINT=1 runs the same checks on the plain M0 image (they must fail there).
run_image="$image"
[ "${MOONRISE_LAMBDA_TEST_WITHOUT_ENTRYPOINT:-0}" = "1" ] && run_image="$base_image"
failures=0
state="$(mktemp -d "${TMPDIR:-/tmp}/moonrise-lambda-rie.XXXXXX")"
container=""
server_pid=""

cleanup() {
    [ -n "$container" ] && docker rm -f "$container" >/dev/null 2>&1
    [ -n "$server_pid" ] && kill "$server_pid" 2>/dev/null
    case "${state:?}" in
        "${TMPDIR:-/tmp}"/moonrise-lambda-rie.*) rm -rf -- "$state" ;;
        *) echo "refusing to remove unexpected path: $state" >&2 ;;
    esac
}
trap cleanup EXIT

check() {
    local description="$1"; shift
    if "$@"; then echo "ok    $description"; else echo "FAIL  $description"; failures=$((failures + 1)); fi
}

free_port() { php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);'; }

echo "building the M0 Lambda image, then the new entrypoint on top"
docker build --quiet --platform linux/arm64 -f "$repo/spike/m0/docker/lambda.Dockerfile" -t "$base_image" "$repo" >/dev/null || exit 1
docker build --quiet --platform linux/arm64 --build-arg BASE="$base_image" -f "$here/entrypoint.Dockerfile" -t "$image" "$here" >/dev/null || exit 1

config_canary="config-canary-$RANDOM$RANDOM"
secret_canary="secret-canary-$RANDOM$RANDOM"

# The bundle, in the canonical form, as chunks on the fake SSM, plus the secret Bref resolves.
reference="$(PACKAGE="$package" FIXTURE_MERGED="$config_canary" SECRET="$secret_canary" STATE="$state" php -r '
    require getenv("PACKAGE")."/vendor/autoload.php";
    $canonical = Moonrise\Runtime\Config\ConfigBundle::canonicalJson(["FIXTURE_MERGED" => getenv("FIXTURE_MERGED")]);
    file_put_contents(getenv("STATE")."/ssm.json", json_encode([
        "/moonrise/a1b2c3/config/v1/0" => $canonical,
        "/moonrise/a1b2c3/secrets/app-key" => getenv("SECRET"),
    ]));
    echo hash("sha256", $canonical);
')"
[ -n "$reference" ] || { echo "could not write the bundle" >&2; exit 1; }

aws_port="$(free_port)"
FAKE_AWS_STATE="$state" php -S "0.0.0.0:$aws_port" "$package/tests/Support/FakeAws/router.php" >/dev/null 2>&1 &
server_pid=$!

rie_port="$(free_port)"
container="$(docker run -d --platform linux/arm64 -p "127.0.0.1:$rie_port:8080" \
    --add-host=host.docker.internal:host-gateway \
    -e AWS_LAMBDA_FUNCTION_NAME=moonrise-a1b2c3-probe \
    -e AWS_REGION=us-east-2 \
    -e AWS_ACCESS_KEY_ID=ASIALAMBDAROLE -e AWS_SECRET_ACCESS_KEY=role-secret -e AWS_SESSION_TOKEN=role-token \
    -e AWS_ENDPOINT_URL="http://host.docker.internal:$aws_port" \
    -e BREF_RUNTIME=function \
    -e MOONRISE_CONFIG_PARAMETERS=/moonrise/a1b2c3/config/v1/0 \
    -e MOONRISE_CONFIG_SHA256="$reference" \
    -e APP_KEY=bref-ssm:/moonrise/a1b2c3/secrets/app-key \
    "$run_image")"

response=""
for _ in $(seq 1 60); do
    response="$(curl -s -m 5 -X POST "http://127.0.0.1:$rie_port/2015-03-31/functions/function/invocations" -d '{}' 2>/dev/null)"
    [ -n "$response" ] && break
    sleep 0.5
done
logs="$(docker logs "$container" 2>&1)"

field() { php -r 'echo json_decode($argv[1], true)[$argv[2]] ?? "";' "$response" "$1"; }
requests() { cat "$state/requests.jsonl" 2>/dev/null; }

check "the function answered through the RIE" test -n "$response"
check "PHP sees the variable moonrise-env merged" test "$(field merged)" = "$config_canary"
check "PHP sees the bref-ssm: secret, resolved by Bref after the merge" test "$(field app_key)" = "$secret_canary"
check "moonrise-env read the bundle in one GetParameters call" test "$(requests | grep -c 'config\\/v1\\/0')" -eq 1
check "with the function's role variables" sh -c "cat '$state/requests.jsonl' | grep 'config\\\\/v1\\\\/0' | grep -q '\"signedWith\":\"ASIALAMBDAROLE\"'"
check "and left the bref-ssm: reference to Bref" sh -c "cat '$state/requests.jsonl' | grep -q 'secrets\\\\/app-key'"
check "no config value reaches the logs" sh -c "! printf '%s' \"\$1\" | grep -q '$config_canary'" _ "$logs"
check "no secret value reaches the logs" sh -c "! printf '%s' \"\$1\" | grep -q '$secret_canary'" _ "$logs"

if [ "$failures" -ne 0 ]; then
    echo "--- response (canaries masked):"; printf '%s\n' "$response" | sed -e "s/$config_canary/[config canary]/g" -e "s/$secret_canary/[secret canary]/g" | tail -5
    echo "--- requests:"; requests
    echo "--- logs (canaries masked):"; printf '%s\n' "$logs" | sed -e "s/$config_canary/[config canary]/g" -e "s/$secret_canary/[secret canary]/g" | tail -30
fi

echo
if [ "$failures" -eq 0 ]; then echo "all passed"; else echo "$failures failed"; exit 1; fi
