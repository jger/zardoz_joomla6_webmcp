#!/usr/bin/env bash
#
# Packages the plugin into an installable Joomla extension zip.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="${ROOT}/plg_system_zardozwebmcp"
DIST="${ROOT}/dist"

VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "${SRC}/zardozwebmcp.xml" | head -n1)"
ZIP="${DIST}/plg_system_zardozwebmcp-${VERSION}.zip"

rm -rf "${DIST}"
mkdir -p "${DIST}"

cd "${SRC}"
zip -r -q "${ZIP}" . \
	-x '*.DS_Store' \
	-x '__MACOSX/*' \
	-x '*.map'

echo "Built ${ZIP}"
