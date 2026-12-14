<?php
/**
 * Updates composer.lock and package-lock.json within the limits of composer.json and package.json, and prepares the
 * next patch release (CHANGELOG, RELEASENOTES.md). Does nothing when no shipped library changes.
 *
 *   php .github/ci/update-libraries.php REPORT.json
 *
 * - Libraries with a published advisory are updated right away.
 * - Everything else waits MIN_AGE_DAYS after its release, so that a bad release can be pulled first.
 * - HELD libraries never change here: see the comment on the constant.
 *
 * The report holds: changed (bool), version, changes (list), heldBack (list) and openAdvisories (list).
 */

const MIN_AGE_DAYS = 3;

// patches/symfony-error-handler/ holds our own copy of this library's files. A new release needs a manual merge; see
// patches/README.md.
const HELD = ['symfony/error-handler'];

// Pinning a library at its current version must work even when that version has an advisory.
putenv('COMPOSER_NO_SECURITY_BLOCKING=1');
putenv('COMPOSER_NO_AUDIT=1');
chdir(dirname(__DIR__, 2));

if (realpath($argv[0]) === __FILE__)
{
	main($argv[1] ?? exit("Usage: php .github/ci/update-libraries.php REPORT.json\n"));
}

function main(string $reportFile): void
{
	$composerBefore = file_get_contents('composer.lock');
	$npmBefore      = file_get_contents('package-lock.json');
	$before         = composerPackages($composerBefore);
	$advisories     = composerAdvisories();
	$vulnerable     = array_values(array_diff(array_keys($advisories), HELD));
	$held           = array_intersect_key($before, array_flip(HELD));

	if ($vulnerable)
	{
		echo 'Security updates first: ', implode(', ', $vulnerable), "\n";
		composerUpdate($held, $vulnerable);
	}

	// The rest, pinning whatever is too new. Pinning one library can change others, so repeat until nothing is too new.
	$secured = file_get_contents('composer.lock');
	$base    = composerPackages($secured);
	$pins    = $held;
	$waiting = [];
	$cutoff  = time() - MIN_AGE_DAYS * 86400;

	for ($round = 0; ; $round++)
	{
		file_put_contents('composer.lock', $secured);

		if ($round > 10)
		{
			throw new RuntimeException('Could not settle on a set of library versions which are all old enough.');
		}

		composerUpdate($pins);
		$tooNew = tooNew($base, composerPackages(file_get_contents('composer.lock')), $cutoff);

		if (!$tooNew)
		{
			break;
		}

		foreach ($tooNew as $name => $package)
		{
			if (!isset($base[$name]))
			{
				// A new dependency which is too new itself: keep today's set, try again tomorrow.
				echo "$name {$package['version']} is a new dependency and too new; only the security updates are applied.\n";
				file_put_contents('composer.lock', $secured);

				break 2;
			}

			$waiting[] = "$name {$package['version']}";
			$pins[$name] = $base[$name];
		}
	}

	run('npm update --package-lock-only --ignore-scripts --no-audit --no-fund --before=' . gmdate('Y-m-d\TH:i:s\Z', $cutoff));
	// Exits with 1 when something is left to fix by hand; the audit below reports that.
	run('npm audit fix --package-lock-only --ignore-scripts --no-fund', [0, 1]);

	$after   = composerPackages(file_get_contents('composer.lock'));
	$changes = [
		...changes($before, $after, $vulnerable),
		...changes(npmPackages($npmBefore), npmPackages(file_get_contents('package-lock.json'))),
	];

	$open = [];

	foreach (composerAdvisories() as $name => $items)
	{
		foreach ($items as $item)
		{
			$open[] = sprintf('%s: %s (%s)', $name, $item['title'], $item['cve'] ?: $item['advisoryId']);
		}
	}

	foreach (json_decode(run('npm audit --package-lock-only --json', [0, 1]), true)['vulnerabilities'] ?? [] as $name => $item)
	{
		$open[] = sprintf('%s (npm): %s', $name, $item['severity']);
	}

	$report = [
		'changed' => (bool) $changes, 'version' => null, 'changes' => $changes, 'heldBack' => $waiting, 'openAdvisories' => $open,
	];

	if ($changes)
	{
		$report['version'] = prepareRelease($changes);
	}
	else
	{
		// Only test tools changed, or nothing at all: not worth a release.
		file_put_contents('composer.lock', $composerBefore);
		file_put_contents('package-lock.json', $npmBefore);
	}

	file_put_contents($reportFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
	echo file_get_contents($reportFile);
}

/** @param array<string, array{version: string, time: int}> $pins Libraries which must stay at the given version */
function composerUpdate(array $pins, array $only = []): void
{
	$command = 'composer update --no-install --no-scripts --no-interaction --no-progress';

	foreach ($pins as $name => $package)
	{
		$command .= ' --with ' . escapeshellarg($name . ':' . $package['version']);
	}

	if ($only)
	{
		$command .= ' --with-all-dependencies --minimal-changes ' . implode(' ', array_map('escapeshellarg', $only));
	}

	run($command);
}

/** The shipped (non-dev) libraries of a composer.lock. */
function composerPackages(string $lock): array
{
	$packages = [];

	foreach (json_decode($lock, true, flags: JSON_THROW_ON_ERROR)['packages'] as $package)
	{
		// Without a release date, assume the library was released just now.
		$packages[$package['name']] = ['version' => $package['version'], 'time' => strtotime($package['time'] ?? 'now')];
	}

	return $packages;
}

function npmPackages(string $lock): array
{
	$packages = [];

	foreach (json_decode($lock, true, flags: JSON_THROW_ON_ERROR)['packages'] as $path => $package)
	{
		if ($path !== '')
		{
			$packages[preg_replace('#^node_modules/#', '', $path)] = ['version' => $package['version']];
		}
	}

	return $packages;
}

function tooNew(array $base, array $now, int $cutoff): array
{
	return array_filter(
		$now,
		fn(array $package, string $name) => $package['version'] !== ($base[$name]['version'] ?? null) && $package['time'] > $cutoff,
		ARRAY_FILTER_USE_BOTH
	);
}

function changes(array $before, array $after, array $security = []): array
{
	$changes = [];

	foreach ($before + $after as $name => $unused)
	{
		$from = $before[$name]['version'] ?? null;
		$to   = $after[$name]['version'] ?? null;

		if ($from === $to)
		{
			continue;
		}

		$changes[] = match (true)
		{
			$from === null => "`$name` $to (new dependency)",
			$to === null   => "`$name` (no longer needed)",
			default        => "`$name` $from to $to" . (in_array($name, $security) ? ' (security)' : ''),
		};
	}

	return $changes;
}

function composerAdvisories(): array
{
	$result = json_decode(run('composer audit --locked --no-dev --abandoned=ignore --format=json', [0, 1]), true, flags: JSON_THROW_ON_ERROR);

	return $result['advisories'];
}

/** Adds the CHANGELOG section and the release notes of the next patch version, and returns that version. */
function prepareRelease(array $changes): string
{
	$changelog = file_get_contents('CHANGELOG');

	if (!preg_match('/^Akeeba Panopticon (\d+)\.(\d+)\.(\d+)/m', $changelog, $m))
	{
		throw new RuntimeException('Cannot find the current version in CHANGELOG.');
	}

	$version  = sprintf('%d.%d.%d', $m[1], $m[2], $m[3] + 1);
	$security = (bool) array_filter($changes, fn(string $change) => str_ends_with($change, '(security)'));
	$summary  = sprintf('%d third-party libraries updated%s', count($changes), $security ? ', including security updates' : '');
	$section  = "Akeeba Panopticon $version\n" . str_repeat('=', 80) . "\n" . ($security ? '! ' : '~ ') . $summary . "\n\n";
	$at       = strpos($changelog, $m[0]);

	file_put_contents('CHANGELOG', substr_replace($changelog, $section, $at, 0));
	file_put_contents('RELEASENOTES.md', "$summary. Nothing else changed.\n\n* " . implode("\n* ", $changes) . "\n");

	return $version;
}

/** Runs a command and returns its standard output. */
function run(string $command, array $okCodes = [0]): string
{
	fwrite(STDERR, "+ $command\n");
	exec($command, $output, $code);

	if (!in_array($code, $okCodes, true))
	{
		throw new RuntimeException("`$command` exited with $code:\n" . implode("\n", $output));
	}

	return implode("\n", $output);
}
