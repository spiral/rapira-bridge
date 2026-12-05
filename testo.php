<?php

declare(strict_types=1);

use Rapira\Sdk\Testing\Testo\RunRapiraPlugin;
use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;

// The plugin downloads the binary, with its bundled PHP, into `runtime/bin` when it is missing.
$rapiraBinary = __DIR__ . '/runtime/bin/rapira' . (\DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');

return new ApplicationConfig(
    src: ['src'],
    suites: [
        new SuiteConfig(name: 'Unit', location: ['tests/Unit']),
        new SuiteConfig(name: 'Feature', location: ['tests/Feature']),
        new SuiteConfig(
            name: 'Acceptance',
            location: ['tests/Acceptance'],
            plugins: SuitePlugins::with(
                new RunRapiraPlugin(binary: $rapiraBinary, workingDirectory: __DIR__ . '/tests/App'),
            ),
        ),
    ],
);
