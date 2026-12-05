<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Exception;

/**
 * The Rapira host hands the process work no registered dispatcher can serve.
 *
 * @api
 */
final class DispatcherNotFoundException extends \RuntimeException {}
