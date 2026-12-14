#!/usr/bin/env bash
# Build the package and the update feed of a release of this fork, without Akeeba's private build tools.
#
#   build/fork-release.sh X.Y.Z     Writes release/panopticon-X.Y.Z.zip and release/update.json
#
# The package is the official 2.6.0 package plus every shipped file this branch changed since the 2.6.0 tag. Changes to
# Composer or NPM dependencies, or to compiled CSS/JS, are NOT picked up: use the full Phing build for those.
#
# Then publish both files in a GitHub release tagged and named X.Y.Z (the updater reads the version from the NAME):
#   gh release create X.Y.Z release/panopticon-X.Y.Z.zip release/update.json -R newlinewebdesign/panopticon -t X.Y.Z -F RELEASENOTES.md
set -euo pipefail

BASE=2.6.0
BASE_SHA=f4291803ec46f08c0952bc776bec8c98b70f1ccbdb54ea0677ffb8b613dbf34a
REPO=newlinewebdesign/panopticon
VERSION=${1:?Usage: build/fork-release.sh X.Y.Z}
[[ $VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Not a version: $VERSION" >&2; exit 1; }

cd "$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
[ -z "$(git status --porcelain)" ] || { echo "Commit your changes first" >&2; exit 1; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
mkdir -p release
rm -f "release/panopticon-$VERSION.zip" release/update.json

curl -fsSL -o "$WORK/base.zip" "https://github.com/getpanopticon/panopticon/releases/download/$BASE/panopticon-$BASE.zip"
echo "$BASE_SHA  $WORK/base.zip" | sha256sum -c --quiet
unzip -q "$WORK/base.zip" -d "$WORK/app"

SHIPPED=(src ViewTemplates languages/*.ini media templates includes patches cli user_code index.php defines.php htaccess.txt)
NEEDS_PHING=$(git diff --name-only "$BASE" HEAD -- composer.json composer.lock package.json package-lock.json 'media/**/*.scss')
[ -z "$NEEDS_PHING" ] || { printf 'These changes need the full Phing build:\n%s\n' "$NEEDS_PHING" >&2; exit 1; }

git diff --name-only --diff-filter=D "$BASE" HEAD -- "${SHIPPED[@]}" | while IFS= read -r f; do rm -f "$WORK/app/$f"; done
git diff --name-only --diff-filter=d "$BASE" HEAD -- "${SHIPPED[@]}" > "$WORK/changed"
git archive HEAD $(cat "$WORK/changed") | tar -x -C "$WORK/app"
sed -e "s/##VERSION##/$VERSION/" -e "s/##DATE##/$(date -u +%F)/" build/templates/version.php > "$WORK/app/version.php"
find "$WORK/app" -name '*.php' -newer "$WORK/changed" -print0 | xargs -0 -r -n1 php -l > /dev/null

php -r '
[, $dir, $out] = $argv;
$zip = new ZipArchive();
$zip->open($out, ZipArchive::CREATE | ZipArchive::EXCL) === true || exit(1);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
	$name = substr($f->getPathname(), strlen($dir) + 1);
	($f->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($f->getPathname(), $name)) || exit(1);
}
$zip->close() || exit(1);' "$WORK/app" "release/panopticon-$VERSION.zip"

VERSION=$VERSION REPO=$REPO php -r '
$v = getenv("VERSION"); $r = getenv("REPO"); $zip = "release/panopticon-$v.zip";
echo json_encode([
	"version"      => $v,
	"date"         => gmdate("Y-m-d"),
	"infoURL"      => "https://github.com/$r/releases/tag/$v",
	"download"     => "https://github.com/$r/releases/download/$v/panopticon-$v.zip",
	"releaseNotes" => file_get_contents("RELEASENOTES.md"),
	"sha256"       => hash_file("sha256", $zip),
	"size"         => filesize($zip),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";' > release/update.json

echo "Changed files in the package:"; sed 's/^/  /' "$WORK/changed"
sha256sum "release/panopticon-$VERSION.zip"
