<?php
/**
 * Builds the release package from this working copy, without Akeeba's private build tools.
 *
 *   composer install --no-dev && php .github/ci/package.php X.Y.Z
 *
 * Writes release/panopticon-X.Y.Z.zip and release/update.json. What goes into the package is decided by the `app`
 * file set of build.xml, the same one Phing uses. Run it in a fresh clone: local files which are not on the exclusion
 * list would end up in the package.
 */

const REPO = 'newlinewebdesign/panopticon';

$version = $argv[1] ?? '';
$root    = dirname(__DIR__, 2);

preg_match('/^\d+\.\d+\.\d+$/', $version) || fail('Usage: php .github/ci/package.php X.Y.Z');
is_file("$root/vendor/autoload.php") || fail('Run composer install --no-dev first.');
is_dir("$root/vendor/phpunit") && fail('vendor/ has the development libraries. Run composer install --no-dev first.');

// The editor, icons and other browser libraries are copied from node_modules by Composer's scripts, which only warn.
foreach (json_decode(file_get_contents("$root/composer.json"), true)['extra']['copy-static'] as $copy)
{
	$path = "$root/{$copy['to']}";
	is_file($path) || (is_dir($path) && count(scandir($path)) > 2) || fail("{$copy['to']} was not built. Did composer install run its scripts?");
}

is_file("$root/media/tinymce/langs/de.js") || fail('The TinyMCE translations were not downloaded.');

$fileSet = simplexml_load_file("$root/build.xml")->xpath('//fileset[@id="app"]')[0] ?? fail('build.xml has no `app` file set.');
$exclude = ['.git/**'];

foreach ($fileSet->exclude as $rule)
{
	$exclude[] = (string) $rule['name'];
}

$regex = '#^(?:' . implode('|', array_map(antToRegex(...), $exclude)) . ')$#';

file_put_contents("$root/version.php", strtr(
	file_get_contents("$root/build/templates/version.php"),
	['##VERSION##' => $version, '##DATE##' => gmdate('Y-m-d')]
));

is_dir("$root/release") || mkdir("$root/release");
$target = "$root/release/panopticon-$version.zip";
@unlink($target);

$zip   = new ZipArchive();
$files = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		fn(SplFileInfo $file) => !preg_match($regex, substr($file->getPathname(), strlen($root) + 1))
	),
	RecursiveIteratorIterator::SELF_FIRST
);

$zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) === true || fail("Cannot create $target");

foreach ($files as $file)
{
	$name = substr($file->getPathname(), strlen($root) + 1);
	($file->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($file->getPathname(), $name)) || fail("Cannot add $name");
}

$count = $zip->numFiles;
$zip->close() || fail("Cannot write $target");

file_put_contents("$root/release/update.json", json_encode([
	'version'      => $version,
	'date'         => gmdate('Y-m-d'),
	'infoURL'      => 'https://github.com/' . REPO . "/releases/tag/$version",
	'download'     => 'https://github.com/' . REPO . "/releases/download/$version/panopticon-$version.zip",
	'releaseNotes' => file_get_contents("$root/RELEASENOTES.md"),
	'sha256'       => hash_file('sha256', $target),
	'size'         => filesize($target),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

printf("%s: %d entries, %.1f MB\n", $target, $count, filesize($target) / 1048576);

/** Ant pattern syntax: `**` crosses folders, `*` does not, and `folder/**` also matches the folder itself. */
function antToRegex(string $pattern): string
{
	$regex = strtr(preg_quote($pattern, '#'), ['/\*\*/' => '/(?:.*/)?', '\*\*/' => '(?:.*/)?', '/\*\*' => '(?:/.*)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]']);

	return $regex;
}

function fail(string $message): never
{
	fwrite(STDERR, "$message\n");

	exit(1);
}
