<?php

declare(strict_types=1);

use Rapira\Sdk\Testing\Testo\RunRapiraPlugin;
use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;

// The binary bundles its own PHP: the asset is picked to match the PHP running the tests, and each version
// gets its own directory, since the plugin downloads only when the binary is missing.
$phpVersion = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
$rapiraBinary = __DIR__ . "/runtime/bin/php-{$phpVersion}/rapira" . (\DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');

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
                ),
            ),
        ),
        // A suite of its own: the server config is chosen per suite.
        new SuiteConfig(
            name: 'GrpcAcceptance',
            location: ['tests/GrpcAcceptance'],
            plugins: SuitePlugins::with(
                new RunRapiraPlugin(
                    binary: $rapiraBinary,
                    workingDirectory: __DIR__ . '/tests/App',
                    phpVersion: $phpVersion,
                    config: __DIR__ . '/tests/App/grpc.toml',
                ),
            ),
        ),
    ],
);
