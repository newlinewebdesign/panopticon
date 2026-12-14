#!/usr/bin/env bash
#
# Upgrade test: installs the current release, updates it to a new package with Panopticon's own updater, and runs the
# same checks before and after. Covers what the other tests do not: the updater, the add-ons in user_code/ and MCP.
#
#   tests/Upgrade/run.sh CURRENT.zip NEW.zip [PHP version] [database image]
#
# Needs Docker with Compose v2, curl, jq and unzip. Uses the bare server of tests/Installation/docker.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
OLD=$(realpath "$1")
NEW=$(realpath "$2")
export INSTALLTEST_ZIP=$OLD INSTALLTEST_PHP=${3:-8.5} INSTALLTEST_DB_IMAGE=${4:-mariadb:11.8} INSTALLTEST_DB_PLATFORM=''
export INSTALLTEST_PORT=${UPGRADETEST_PORT:-4293}

BASE=http://localhost:$INSTALLTEST_PORT
PASSWORD='Adm1n-P@ssw0rd!'
WORK=$(mktemp -d)
FAILED=0

compose() { docker compose -f "$ROOT/tests/Installation/docker/compose.yml" -p panopticon_upgradetest "$@"; }
app() { compose exec -T -u www-data -w /var/www/html php "$@"; }
cli() { app php cli/panopticon.php "$@"; }
sql() { compose exec -T db sh -c 'exec $(command -v mariadb || command -v mysql) -N -B -uroot -pinstalltest panopticon'; }
read_version() { grep -i 'PANOPTICON_VERSION' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n1; }
version() { app cat version.php | read_version; }

finish() {
	mkdir -p "$ROOT/release"
	compose logs --no-color > "$ROOT/release/upgrade-containers.log" 2>&1 || true
	compose down -v --remove-orphans > /dev/null 2>&1 || true
}
trap finish EXIT

pass() { echo "  ok    $1"; }
fail() { echo "  FAIL  $1"; FAILED=1; }

# check NAME STATUS PATTERN curl-arguments...: the response must have this status and contain the pattern
check() {
	local name=$1 status=$2 pattern=$3 code
	shift 3
	code=$(curl -sS -m 60 -o "$WORK/body" -w '%{http_code}' "$@" || true)
	if [[ $code == "$status" ]] && grep -qE "$pattern" "$WORK/body" && ! grep -qE '(Fatal|Parse) error:|Uncaught ' "$WORK/body"; then
		pass "$name"
	else
		fail "$name: HTTP $code (expected $status matching '$pattern')"
		sed 's/<[^>]*>//g' "$WORK/body" | grep -v '^\s*$' | head -n 25 | cut -c1-300 | sed 's/^/        /'
	fi
}

checks() {
	local handler="$BASE/index.php?view=api&handler=V1%5C" token="X-Panopticon-Token: $TOKEN" json='Content-Type: application/json'
	local csrf jar="$WORK/cookies"
	echo "== Checks on $(version)"

	rm -f "$jar"
	curl -sS -c "$jar" -o "$WORK/login" "$BASE/index.php?view=login"
	csrf=$(grep -oP 'name="token" value="\K[^"]+' "$WORK/login" | head -n1 || true)
	curl -sS -o /dev/null -b "$jar" -c "$jar" --data-urlencode username=admin --data-urlencode "password=$PASSWORD" \
		--data-urlencode "token=$csrf" "$BASE/index.php?view=login&task=login"

	check 'dashboard, signed in'         200 'Upgrade Test Site'          -b "$jar" "$BASE/index.php?view=main"
	check 'site page'                    200 'Upgrade Test Site'          -b "$jar" "$BASE/index.php?view=site&task=read&id=$SITE"
	check 'J2Commerce audit page'        200 'Upgrade Test Site'          -b "$jar" "$BASE/index.php?view=j2commerceaudit"
	check 'J2Commerce audit, one site'   200 'J2Store'                    -b "$jar" "$BASE/index.php?view=j2commerceaudit&task=site&id=$SITE"
	check 'J2Commerce audit, CSV export' 200 'com_j2store'                -b "$jar" "$BASE/index.php?view=j2commerceaudit&task=export&id=$SITE&bucket=j2storeCount"
	check 'core API: list of sites'      200 'Upgrade Test Site'          -H "$token" "$BASE/index.php/api/v1/sites"
	check 'core API without a token'     401 '.'                          "$BASE/index.php/api/v1/sites"
	# The test site does not exist, so its profiles cannot be listed: 502 is the add-on's own answer to that.
	check 'Rooms backup profiles'        502 'akeebabackup.unreachable'   -H "$token" "${handler}Site%5CRoomsBackupProfiles&id=$SITE"
	check 'Rooms backup summary'         200 '"lastOffsite"'              -H "$token" "${handler}Site%5CRoomsBackupSummary&id=$SITE"
	check 'onboarding template'          200 '"template"'                 -H "$token" "${handler}Onboarding%5CTemplate"
	check 'onboarding status'            200 '.'                          -H "$token" "${handler}Onboarding%5CStatus"
	check 'MCP: list of tools'           200 '"list_sites"'               -H "$token" -H "$json" "$BASE/index.php/mcp" \
		-d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
	check 'MCP: call a tool'             200 'Upgrade Test Site'          -H "$token" -H "$json" "$BASE/index.php/mcp" \
		-d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_sites","arguments":{}}}'
	check 'MCP without a token'          401 '.'                          -H "$json" "$BASE/index.php/mcp" \
		-d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'

	if cli list > "$WORK/cli" 2>&1; then pass 'command line'; else fail 'command line'; tail -n 20 "$WORK/cli"; fi

	compose exec -T php cat /var/log/php/error.log > "$WORK/php.log"
	if [[ -s $WORK/php.log ]]; then fail 'PHP error log is not empty'; head -n 20 "$WORK/php.log"; else pass 'PHP error log is empty'; fi
	compose exec -T php truncate -s 0 /var/log/php/error.log
}

TO=$(unzip -p "$NEW" version.php | read_version)

compose up -d --build --wait
compose exec -T php php /lab/lab-reset.php

echo '== Installing the current release'
cli config:create --driver mysqli --host db --user panopticon --password panopticon --name panopticon --prefix pnptc_
cli config:set finished_setup true
cli config:set mcp_enabled true
cli database:update
# Reports a failure even when it works, see tests/WebServer/docker/docker-entrypoint-fpm.sh
cli user:create --username=admin --password="$PASSWORD" --name=Admin --email=admin@example.com --overwrite || true

jq -nc --argjson now "$(date +%s)" '
	def ext($id; $name; $type; $element; $key): {($id | tostring): {
		extension_id: $id, name: $name, type: $type, element: $element, folder: "", client_id: 1, author: "", authorUrl: "",
		authorEmail: "", naughtyUpdates: false, description: $name, enabled: 1,
		version: {current: "1.0.0", new: "1.0.0", compat: null}, hasUpdateSites: true, downloadkey: {supported: $key, valid: $key}
	}};
	{
		cmsType: "joomla", config: {apiKey: "ZTJlLXRva2Vu", groups: []},
		core: {
			current: {version: "5.4.0", stability: "stable"}, latest: {version: "5.4.0", stability: "stable"},
			canUpgrade: false, php: "8.3.0", lastAttempt: $now
		},
		extensions: {
			lastAttempt: $now,
			list: (ext(700; "J2Store"; "component"; "com_j2store"; false) + ext(701; "Akeeba Backup"; "package"; "pkg_akeebabackup"; true))
		}
	}' > "$WORK/site.json"
sql <<< "INSERT INTO pnptc_sites (name, url, enabled, created_by, created_on, config)
	SELECT 'Upgrade Test Site', 'http://panopticon-e2e.invalid/', 1, id, NOW(), '$(cat "$WORK/site.json")' FROM pnptc_users WHERE username = 'admin'"
SITE=$(sql <<< 'SELECT MAX(id) FROM pnptc_sites')
TOKEN=$(cli token:create --username=admin | tr -d '\r\n')
compose exec -T php truncate -s 0 /var/log/php/error.log

checks

if (( FAILED )); then
	echo 'The current release already fails these checks, so they would prove nothing about the new one.'
	exit 1
fi

echo '== Updating with the built-in updater'
FROM=$(version)
jq -n --arg v "$TO" --arg sha "$(sha256sum "$NEW" | cut -d' ' -f1)" --argjson size "$(stat -c %s "$NEW")" '{
	version: $v, date: "2026-01-01", infoURL: "http://localhost/feed/", download: "http://localhost/feed/new.zip",
	releaseNotes: "Test", sha256: $sha, size: $size}' > "$WORK/update.json"
compose exec -T php mkdir /var/www/html/feed
compose cp "$NEW" php:/var/www/html/feed/new.zip
compose cp "$WORK/update.json" php:/var/www/html/feed/update.json
compose exec -T php chmod -R a+rX /var/www/html/feed

# Files which an installation adds by itself must survive: a local bootstrap.php and a custom theme.
app sh -c 'cat > user_code/bootstrap.php' <<'PHP'
<?php
defined('AKEEBA') || die;
$container = \Akeeba\Panopticon\Factory::getContainer();
$container['primaryUpdateUrl'] = 'http://localhost/feed/update.json';
$container['updateStreamUrl']  = 'http://localhost/feed/none.json';
PHP
app sh -c 'mkdir -p templates/upgradetest && echo keep > templates/upgradetest/marker.txt'

cli selfupdate:run --force
cli selfupdate:cleanup

if [[ $(version) == "$TO" && $TO != "$FROM" ]]; then pass "updated from $FROM to $TO"; else fail "version is $(version), expected $TO"; fi
if [[ $(app cat templates/upgradetest/marker.txt) == keep ]]; then pass 'custom theme kept'; else fail 'custom theme lost'; fi
if app test -f user_code/bootstrap.php; then pass 'local bootstrap.php kept'; else fail 'local bootstrap.php lost'; fi

# PHP-FPM checks for changed files every few seconds.
sleep 5

checks

if (( FAILED )); then echo "The update to $TO FAILED."; exit 1; fi
echo "The update to $TO passed."
