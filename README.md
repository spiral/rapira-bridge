<p align="center">
    <a href="https://spiral.dev"><img alt="Spiral Framework" src="https://github.com/spiral/.github/raw/main/logo.svg" style="display: block"></a>
</p>

<p align="center">Rapira application server integration for Spiral Framework</p>

<div align="center">

[![Documentation](https://img.shields.io/badge/Documentation-blue?style=for-the-badge&logo=gitbook&logoColor=white)](https://rapira.rs/docs/dispatcher/)
[![Sponsor](https://img.shields.io/static/v1?style=for-the-badge&label=&message=Sponsor&logo=githubsponsors&logoColor=white&color=%23EA4AAA)](https://github.com/sponsors/spiral)

[![Psalm Level](https://shepherd.dev/github/spiral/rapira-bridge/level.svg)](https://shepherd.dev/github/spiral/rapira-bridge)
[![Type Coverage](https://shepherd.dev/github/spiral/rapira-bridge/coverage.svg)](https://shepherd.dev/github/spiral/rapira-bridge)
[![Codecov](https://codecov.io/gh/spiral/rapira-bridge/branch/1.x/graph/badge.svg)](https://app.codecov.io/gh/spiral/rapira-bridge/tree/1.x)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fspiral%2Frapira-bridge%2F1.x)](https://dashboard.stryker-mutator.io/reports/github.com/spiral/rapira-bridge/1.x)

</div>

<br />

Runs a [Spiral](https://spiral.dev) application under [Rapira](https://rapira.rs), the PHP application server
written in Rust.

The bridge serves HTTP in every Rapira mode:

- **dispatcher** — one long-lived PHP process takes request/response exchanges from the host, runs each
  through the Spiral HTTP pipeline and writes the response back;
- **worker** — one long-lived PHP process takes requests one after another through the SAPI superglobals;
- **classic** — the application boots for every request, as under PHP-FPM. A request under PHP-FPM or another
  web SAPI is served the same way, so the bridge takes the place of `spiral/sapi-bridge`.

## Get Started

### Installation

```bash
composer require spiral/rapira-bridge
```

[![PHP](https://img.shields.io/packagist/php-v/spiral/rapira-bridge.svg?style=flat-square&logo=php)](https://packagist.org/packages/spiral/rapira-bridge)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/spiral/rapira-bridge.svg?style=flat-square&logo=packagist)](https://packagist.org/packages/spiral/rapira-bridge)
[![License](https://img.shields.io/packagist/l/spiral/rapira-bridge.svg?style=flat-square)](LICENSE)
[![Total Downloads](https://img.shields.io/packagist/dt/spiral/rapira-bridge.svg?style=flat-square)](https://packagist.org/packages/spiral/rapira-bridge/stats)

The bridge needs Spiral Framework 3.15.6+ and a PSR-7 and PSR-17 implementation, e.g.
[`spiral/nyholm-bridge`](https://github.com/spiral/nyholm-bridge).

### Usage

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

Point the Rapira pool at it in the mode of your choice:

```toml
# rapira.toml
[http]
listen = "0.0.0.0:8080"

[http.pool]
entrypoint = "app.php"
mode = "dispatcher" # or "worker", or "classic"
```

```bash
rapira serve
```

## What the bridge does

- `RapiraBootloader` exposes the runtime to the container: `Rapira\Mode`, `Rapira\Dispatcher` and
  `Rapira\Http\HttpDispatcher`. When the pool hands the process work no bootloader serves, it fails with a
  hint which bootloader is missing.
- `HttpBootloader` registers the HTTP dispatchers, and the kernel picks the one for the mode the host
  launched the process in. Both build the PSR-7 request with [`rapira/http`](https://github.com/rapira-rs/http-php)
  and run it through `Spiral\Http\Http`.
  - In the dispatcher mode the request comes from an exchange, and the response is written back into it: a
    small body in one write, a large one streamed in chunks.
  - In the worker and classic modes the request comes from the superglobals, and the response leaves through
    `header()` and `echo`: a small body in one write, a large one, or one of unknown size, streamed in chunks,
    each flushed at once. The client gets the response before the application is finalized.
- A body is read and written in chunks of `chunkSize` from the Spiral HTTP config (`app/config/http.php`); a
  body of known size up to it goes out in one write. Unset, it is 8 MiB in the dispatcher mode and 2 MiB in the
  worker and classic modes.
- Requests are served one at a time, and the application is finalized after each of them.
- A failure in the handler, or in the response body before the head went out, is reported to the exception
  handler and answered with `500` — with the error details outside the production environment. A failure after
  the head went out is only reported: in the dispatcher mode the host breaks the connection, in the worker and
  classic modes the response ends where the body failed.
- A response to `HEAD` declares the length of the body a `GET` would get, without sending it — when the body
  knows its size or the application declared `Content-Length`.

## Limitations

- In the worker and classic modes PHP appends `;charset=UTF-8` to a `text/*` content type that names no charset.
- In the worker and classic modes output printed outside the response, such as a debug `echo` in a middleware,
  goes out ahead of it, as under PHP-FPM: the response is refused and the failure reported. Catching such
  output is the job of a middleware. Output buffers still open when the response goes out, such as the one of
  `output_buffering`, are closed first, so a streamed body is not held back, and what they hold is dropped.
- With `spiral/sapi-bridge` in the same kernel, keep `HttpBootloader` among the `LOAD` bootloaders, not the app
  ones: `SapiBootloader` adds its dispatcher once `LOAD` has booted, and under Rapira, where `PHP_SAPI` is not
  `cli`, it takes every process it is asked about first.

## Testing

```bash
composer test             # all suites, the acceptance one included
composer test:unit
composer test:feature     # the application against a scripted Rapira runtime
composer test:acceptance  # the application under the real `rapira` binary, downloaded on demand, and `php -S`
```

Static analysis, mutation testing and code style run from isolated installs in `vendor-bin`:

```bash
composer bin all install
composer psalm
composer infect
composer cs:fix
```
