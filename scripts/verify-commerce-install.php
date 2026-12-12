<?php

declare(strict_types=1);

use Composer\InstalledVersions;

$root = dirname(__DIR__);

require $root.'/vendor/autoload.php';

$lock = json_decode(file_get_contents($root.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$checked = 0;

foreach ($lock['packages'] as $package) {
    $dist = $package['dist'] ?? [];

    if (($dist['type'] ?? null) !== 'path' || ! str_starts_with($dist['url'] ?? '', '../commerce/packages/')) {
        continue;
    }

    $name = $package['name'];
    $expectedPath = realpath($root.'/'.$dist['url']);
    $reference = $dist['reference'] ?? null;

    if (! InstalledVersions::isInstalled($name, false)
        || ! is_string($reference)
        || $reference === ''
        || InstalledVersions::getReference($name) !== $reference
        || $expectedPath === false
        || realpath(InstalledVersions::getInstallPath($name) ?? '') !== $expectedPath) {
        fwrite(STDERR, "Commerce installation does not match composer.lock: {$name}\n");
        exit(1);
    }

    $checked++;
}

if ($checked === 0) {
    fwrite(STDERR, "No locked Commerce runtime packages found.\n");
    exit(1);
}

printf("Verified %d locked Commerce runtime packages.\n", $checked);
