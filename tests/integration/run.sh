#!/usr/bin/env bash
#
# End-to-end check: install the plugin on a real Joomla site and confirm the
# site's HTML comes back annotated.
#
#   ./run.sh            run the test and tear the stack down
#   ./run.sh --keep     leave the site running afterwards for poking at
#
# Requires docker with the compose plugin. Everything else runs in containers.
#
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${HERE}/../.." && pwd)"
ARTIFACTS="${HERE}/artifacts"
PORT="${JOOMLA_PORT:-8380}"
KEEP=0

[[ "${1:-}" == "--keep" ]] && KEEP=1

compose() { docker compose -f "${HERE}/docker-compose.yml" "$@"; }
step()    { printf '\n\033[1m==> %s\033[0m\n' "$1"; }
die()     { printf '\n\033[31mFAILED: %s\033[0m\n' "$1" >&2; exit 1; }

cleanup() {
	local code=$?

	if [[ ${KEEP} -eq 1 ]]; then
		printf '\nStack left running on http://localhost:%s (admin / webmcp-integration-test-pw)\n' "${PORT}"
		printf 'Tear it down with: docker compose -f %s down -v\n' "${HERE}/docker-compose.yml"
	else
		step "Tearing down"
		compose down -v --remove-orphans >/dev/null 2>&1 || true
	fi

	exit "${code}"
}
trap cleanup EXIT

command -v docker >/dev/null || die "docker is not installed"
docker compose version >/dev/null 2>&1 || die "the docker compose plugin is not available"

step "Building the extension package"
bash "${ROOT}/build.sh"
ZIP_HOST="$(ls -1 "${ROOT}"/dist/*.zip | head -n1)"
ZIP_NAME="$(basename "${ZIP_HOST}")"
echo "using ${ZIP_NAME}"

step "Starting Joomla and MySQL"
compose down -v --remove-orphans >/dev/null 2>&1 || true
compose up -d --wait || die "the stack did not become healthy - check 'docker compose logs'"

step "Waiting for the Joomla installation to finish"
for attempt in $(seq 1 60); do
	if curl -fsS -o /dev/null "http://localhost:${PORT}/index.php"; then
		break
	fi

	if [[ ${attempt} -eq 60 ]]; then
		compose logs joomla | tail -40
		die "the site never came up. If the image tag changed, set JOOMLA_IMAGE to a valid one."
	fi

	sleep 2
done
echo "site responding on http://localhost:${PORT}"

step "Installing the plugin"
# Joomla unpacks a package into a sibling directory of the package itself, so
# the zip has to sit somewhere writable - /opt/webmcp/dist is mounted read-only.
PKG="/var/www/html/tmp/${ZIP_NAME}"
compose exec -T joomla cp "/opt/webmcp/dist/${ZIP_NAME}" "${PKG}" \
	|| die "could not stage the package inside the container"

# Joomla's own console command, so failures come back with a real reason
# instead of a boolean. Falls back to the Installer API if the command is
# missing from this Joomla build.
#
# Capture first, then grep: piping straight into `grep -q` makes grep exit on
# the first match, which SIGPIPEs the docker exec, and `pipefail` then reports
# the whole pipeline as failed however the grep itself went.
COMMANDS="$(compose exec -T joomla php /var/www/html/cli/joomla.php list 2>/dev/null || true)"

if grep -q 'extension:install' <<<"${COMMANDS}"; then
	compose exec -T joomla php /var/www/html/cli/joomla.php extension:install \
		--path="${PKG}" -vv \
		|| die "the extension did not install"
else
	echo "extension:install not available, using the Installer API"
	compose exec -T joomla php /opt/webmcp/scripts/setup.php install "${PKG}" \
		|| die "the extension did not install"
fi

compose exec -T joomla php /opt/webmcp/scripts/setup.php verify \
	|| die "the plugin is not registered in #__extensions after installing"

step "Creating the fixture page"
FIXTURE_URL="$(compose exec -T joomla php /opt/webmcp/scripts/setup.php seed | tr -d '\r' | tail -n1)"
[[ -n "${FIXTURE_URL}" ]] || die "the fixture page was not created"
echo "fixture at ${FIXTURE_URL}"

mkdir -p "${ARTIFACTS}"

step "Capturing the page with the plugin enabled"
compose exec -T joomla php /opt/webmcp/scripts/setup.php enable
curl -fsSL "http://localhost:${PORT}/${FIXTURE_URL}" -o "${ARTIFACTS}/enabled.html" \
	|| die "could not fetch the fixture page"

step "Capturing the page with the plugin disabled"
compose exec -T joomla php /opt/webmcp/scripts/setup.php disable
curl -fsSL "http://localhost:${PORT}/${FIXTURE_URL}" -o "${ARTIFACTS}/disabled.html" \
	|| die "could not fetch the fixture page"

step "Checking the annotations"
python3 "${HERE}/assert_annotations.py" \
	--enabled "${ARTIFACTS}/enabled.html" \
	--disabled "${ARTIFACTS}/disabled.html"

printf '\n\033[32mIntegration test passed.\033[0m Captured pages are in %s\n' "${ARTIFACTS#"${ROOT}/"}"
