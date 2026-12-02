<?php

declare(strict_types=1);

$commerce = realpath($argv[1] ?? __DIR__.'/../../commerce');

if ($commerce === false || ! is_dir($commerce.'/packages')) {
    fwrite(STDERR, "Commerce source checkout is required.\n");
    exit(1);
}

$prefixes = [];
$classesByBasename = [];

foreach (glob($commerce.'/packages/*/composer.json') ?: [] as $manifest) {
    $source = file_get_contents($manifest);
    if ($source === false) {
        throw new RuntimeException("Unable to read {$manifest}.");
    }

    $package = json_decode($source, true, flags: JSON_THROW_ON_ERROR);

    foreach ($package['autoload']['psr-4'] ?? [] as $prefix => $directories) {
        if (! str_starts_with($prefix, 'AIArmada\\')) {
            continue;
        }

        foreach ((array) $directories as $directory) {
            $root = realpath(dirname($manifest).'/'.$directory);

            if ($root === false) {
                continue;
            }

            $prefixes[$prefix][] = $root;

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $class = $prefix.str_replace(DIRECTORY_SEPARATOR, '\\', substr($file->getPathname(), strlen($root) + 1, -4));
                $classesByBasename[$file->getBasename('.php')][] = $class;
            }
        }
    }
}

if ($prefixes === []) {
    fwrite(STDERR, "Commerce PSR-4 namespaces were not found.\n");
    exit(1);
}

uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
$missing = [];

$check = static function (string $name, string $path, int $line) use ($prefixes, &$missing): void {
    $name = ltrim($name, '\\');

    if (! preg_match('/(?:^|\\\\)[A-Z][A-Za-z0-9_]*$/D', $name)) {
        return;
    }

    foreach ($prefixes as $prefix => $roots) {
        if (! str_starts_with($name, $prefix)) {
            continue;
        }

        $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($name, strlen($prefix)));

        foreach ($roots as $root) {
            if (is_file($root.'/'.$relative.'.php') || is_dir($root.'/'.$relative)) {
                return;
            }
        }

        $missing[$name][$path.':'.$line] = true;

        return;
    }
};

$project = dirname(__DIR__);
$scanned = 0;

foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'resources/views', 'tools'] as $directory) {
    if (! is_dir($project.'/'.$directory)) {
        continue;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $path = substr($file->getPathname(), strlen($project) + 1);

        if (str_starts_with($path, 'bootstrap/cache/')) {
            continue;
        }

        $scanned++;
        $source = file_get_contents($file->getPathname());
        if ($source === false) {
            throw new RuntimeException("Unable to read {$path}.");
        }

        $tokens = array_values(array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || ! in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || ! str_starts_with(ltrim($token[1], '\\'), 'AIArmada\\')) {
                continue;
            }

            if (is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_NS_SEPARATOR && ($tokens[$i + 2] ?? null) === '{') {
                $prefix = $token[1].'\\';
                $nextEntry = true;

                for ($i += 3; $i < $count && $tokens[$i] !== '}'; $i++) {
                    $member = $tokens[$i];

                    if ($member === ',') {
                        $nextEntry = true;
                    } elseif ($nextEntry) {
                        if (is_array($member) && in_array($member[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                            $check($prefix.$member[1], $path, $member[2]);
                        }

                        $nextEntry = false;
                    }
                }

                continue;
            }

            $check($token[1], $path, $token[2]);
        }
    }
}

ksort($missing);

foreach ($missing as $class => $locations) {
    $basename = substr($class, strrpos($class, '\\') + 1);
    $package = explode('\\', $class)[1];
    $candidates = array_values(array_filter($classesByBasename[$basename] ?? [], static fn (string $candidate): bool => str_starts_with($candidate, 'AIArmada\\'.$package.'\\')));
    sort($candidates);
    $paths = array_keys($locations);
    sort($paths);
    fwrite(STDERR, $class."\n");
    fwrite(STDERR, '  Candidates: '.($candidates === [] ? '(none)' : implode(', ', $candidates))."\n");
    fwrite(STDERR, '  References: '.implode(', ', $paths)."\n");
}

printf("Checked %d PHP files against %d Commerce namespaces; %d unresolved names.\n", $scanned, count($prefixes), count($missing));
exit($missing === [] ? 0 : 1);
