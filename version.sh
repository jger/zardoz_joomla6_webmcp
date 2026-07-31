#!/usr/bin/env bash
#
# Writes a release version into every file that carries one.
#
# Called by semantic-release during the prepare step, before build.sh runs, so
# the packaged zip and the extension manifest always agree.
#
#   ./version.sh 1.2.3
#
set -euo pipefail

VERSION="${1:-}"

if [[ -z "${VERSION}" ]]; then
	echo "Usage: $0 <version>" >&2
	exit 1
fi

if [[ ! "${VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+([-+].+)?$ ]]; then
	echo "Refusing to write '${VERSION}': not a semantic version." >&2
	exit 1
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MANIFEST="${ROOT}/plg_system_zardozwebmcp/zardozwebmcp.xml"
ASSETS="${ROOT}/plg_system_zardozwebmcp/media/joomla.asset.json"

# The extension manifest: the version Joomla shows and compares on update.
perl -0pi -e "s{<version>.*?</version>}{<version>${VERSION}</version>}" "${MANIFEST}"

# The web asset registry: Joomla appends this to script and style URLs, so a
# stale value here leaves visitors on cached JavaScript after an update.
perl -0pi -e "s{(\"version\"\s*:\s*)\"[^\"]*\"}{\${1}\"${VERSION}\"}" "${ASSETS}"

echo "Set version ${VERSION} in:"
echo "  ${MANIFEST#"${ROOT}/"}"
echo "  ${ASSETS#"${ROOT}/"}"

# Fail loudly rather than shipping a mislabelled package.
grep -q "<version>${VERSION}</version>" "${MANIFEST}"
grep -q "\"version\": \"${VERSION}\"" "${ASSETS}"
