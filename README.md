# Rapira bridge for Spiral Framework

[![PHP](https://img.shields.io/packagist/php-v/spiral/rapira-bridge.svg?style=flat-square&logo=php)](https://packagist.org/packages/spiral/rapira-bridge)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/spiral/rapira-bridge.svg?style=flat-square&logo=packagist)](https://packagist.org/packages/spiral/rapira-bridge)
[![testo](https://github.com/spiral/rapira-bridge/actions/workflows/testo.yml/badge.svg?branch=1.x)](https://github.com/spiral/rapira-bridge/actions/workflows/testo.yml)
[![static analysis](https://github.com/spiral/rapira-bridge/actions/workflows/psalm.yml/badge.svg?branch=1.x)](https://github.com/spiral/rapira-bridge/actions/workflows/psalm.yml)
[![Codecov](https://img.shields.io/codecov/c/github/spiral/rapira-bridge/1.x?style=flat-square&logo=codecov)](https://app.codecov.io/gh/spiral/rapira-bridge)

Runs a [Spiral](https://spiral.dev) application under [Rapira](https://rapira.rs), the PHP application server
written in Rust.

The bridge serves HTTP in Rapira's **dispatcher mode**: one long-lived PHP process takes request/response
exchanges from the host, runs each through the Spiral HTTP pipeline and writes the response back.

## Requirements

- PHP 8.4+
- Spiral Framework 3.15.6+
- a PSR-7 and PSR-17 implementation, e.g. [`spiral/nyholm-bridge`](https://github.com/spiral/nyholm-bridge)

## Installation

```bash
composer require spiral/rapira-bridge
```

## Usage

Add the HTTP bootloader to the application kernel:

```php
use Spiral\RapiraBridge\Bootloader as RapiraBridge;

class Kernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        // ...
        RapiraBridge\HttpBootloader::class,
    ];
}
```

The entry script is the usual Spiral one; the kernel picks the dispatcher from the mode the host launched the
process in:

```php
// app.php
use App\Application\Kernel;

require __DIR__ . '/vendor/autoload.php';

Kernel::create(directories: ['root' => __DIR__])->run()?->serve();
```

Point the Rapira pool at it in dispatcher mode:

```toml
# rapira.toml
[http]
listen = "0.0.0.0:8080"

[http.pool]
entrypoint = "app.php"
mode = "dispatcher"
```

```bash
rapira serve
```

### What the bridge does

- `RapiraBootloader` exposes the runtime to the container: `Rapira\Mode`, `Rapira\Dispatcher` and
  `Rapira\Http\HttpDispatcher`. When the pool hands the process a dispatcher no bootloader serves, it fails
  with a hint which bootloader is missing.
- `HttpBootloader` registers the HTTP dispatcher. It hydrates a PSR-7 request from each exchange with
  [`rapira/http`](https://github.com/rapira-rs/http-php), runs it through `Spiral\Http\Http` and writes the
  response into the exchange: a small body in one write, a large one streamed in chunks.
- Requests are served one at a time, and the application is finalized after each of them.
- A failure in the handler, or in the response body before the head went out, is reported to the exception
  handler and answered with `500` — with the error details outside the production environment. A failure
  after the head went out leaves the response unfinished, and the host breaks the connection.
- A response to `HEAD` declares the length of the body a `GET` would get, without sending it — when the body
  knows its size or the application declared `Content-Length`.

### Limitations

- Only the dispatcher mode is served. The worker mode is reported as unsupported; the classic mode is a plain
  SAPI request and is left to other dispatchers.
- The kernel serves with the first dispatcher that accepts the process. Under Rapira `PHP_SAPI` is not `cli`,
  so a SAPI dispatcher (`spiral/sapi-bridge`) loaded before `HttpBootloader` takes the process over: keep it
  after, or out of a kernel that runs under Rapira.

## Testing

```bash
composer test             # all suites, the acceptance one included
composer test:unit
composer test:feature     # the application against a scripted Rapira runtime
composer test:acceptance  # the application under the real `rapira` binary, downloaded on demand
```

Static analysis, mutation testing and code style run from isolated installs in `vendor-bin`:

```bash
composer bin all install
composer psalm
composer infect
composer cs:fix
```

## License

MIT License (MIT). Please see [`LICENSE`](./LICENSE) for more information. Maintained by
[Spiral Scout](https://spiralscout.com).
