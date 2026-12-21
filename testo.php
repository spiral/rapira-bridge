<?php

declare(strict_types=1);

use Rapira\Sdk\Testing\Testo\RunRapiraPlugin;
use Spiral\RapiraBridge\Tests\Acceptance\Support\Telemetry\TelemetryPlugin;
use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;

// The binary bundles its own PHP: the asset is picked to match the PHP running the tests. The plugin downloads
// only when the binary is missing, so each rapira minor and PHP version gets its own directory.
// rapira 0.x minors break `tests/App/rapira.toml`, so the release stays on the minor it is written for.
$rapiraVersion = '0.11';
$phpVersion = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
$rapiraBinary = __DIR__ . "/runtime/bin/rapira-{$rapiraVersion}/php-{$phpVersion}/rapira"
    . (\DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');

return new ApplicationConfig(
    src: ['src'],
    suites: [
        new SuiteConfig(name: 'Unit', location: ['tests/Unit']),
        new SuiteConfig(name: 'Feature', location: ['tests/Feature']),
        new SuiteConfig(
            name: 'Acceptance',
            location: ['tests/Acceptance'],
            plugins: SuitePlugins::with(
                new RunRapiraPlugin(
                    binary: $rapiraBinary,
                    workingDirectory: __DIR__ . '/tests/App',
                    phpVersion: $phpVersion,
                    version: "^{$rapiraVersion}",
                ),
                new TelemetryPlugin(__DIR__ . '/vendor/buggregator/trap/bin/trap'),
            ),
        ),
    ],
);
