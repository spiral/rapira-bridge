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

The bridge serves HTTP and unary gRPC in Rapira's **dispatcher mode**: one long-lived PHP process takes units
of work from the host — request/response exchanges or gRPC calls — and answers them one after another.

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

### gRPC

Add `RapiraBridge\GrpcBootloader::class` to the kernel and bind a `Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface`
implementation. The handler receives Rapira's native `Rapira\Grpc\UnaryCall`: the method name in its context
and the request as binary protobuf. It routes and decodes the call itself, and answers it with `respond()` or
`fail()`:

```php
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;

final class EchoHandler implements UnaryCallHandlerInterface
{
    public function handle(UnaryCall $call): void
    {
        $call->getContext()->method === 'example.Echo/Ping'
            or throw new GrpcException(StatusCode::Unimplemented, 'Unknown method.');

        $call->respond($call->getMessage());
    }
}
```

```php
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;

final class GrpcHandlerBootloader extends Bootloader
{
    public function defineSingletons(): array
    {
        return [UnaryCallHandlerInterface::class => EchoHandler::class];
    }
}
```

The host dispatches by a protobuf descriptor set, built with its imports:
`buf build proto --as-file-descriptor-set -o runtime/api.binpb`. The gRPC pool runs the same entry script:

```toml
# rapira.toml
[grpc]
listen = "0.0.0.0:50051"
descriptor_set = "runtime/api.binpb"
services = ["example.Echo"]

[grpc.pool]
entrypoint = "app.php"
mode = "dispatcher"
```

## What the bridge does

- `RapiraBootloader` exposes the runtime to the container: `Rapira\Mode`, `Rapira\Dispatcher`,
  `Rapira\Http\HttpDispatcher` and `Rapira\Grpc\GrpcDispatcher`. When the pool hands the process a dispatcher
  no bootloader serves, it fails with a hint which bootloader is missing.
- `HttpBootloader` registers the HTTP dispatcher. It hydrates a PSR-7 request from each exchange with
  [`rapira/http`](https://github.com/rapira-rs/http-php), runs it through `Spiral\Http\Http` and writes the
  response into the exchange: a small body in one write, a large one streamed in chunks.
- Requests are served one at a time, and the application is finalized after each of them.
- A failure in the handler, or in the response body before the head went out, is reported to the exception
  handler and answered with `500` — with the error details outside the production environment. A failure
  after the head went out leaves the response unfinished, and the host breaks the connection.
- A response to `HEAD` declares the length of the body a `GET` would get, without sending it — when the body
  knows its size or the application declared `Content-Length`.
- `GrpcBootloader` registers the gRPC dispatcher. A worker without a bound handler fails at its start. Each
  unary call goes to the handler, and the application is finalized after it. A `GrpcException` fails the call
  with its status; any other failure is reported and fails it with `INTERNAL` — with the exception message
  outside the production environment. A call the handler leaves unanswered fails with `INTERNAL` too.

> [!WARNING]
> Spiral treats an unset `APP_ENV` as a local environment, so error details — HTTP error pages and gRPC status
> messages — reach the clients. Set `APP_ENV=production` wherever the server faces them.

## Limitations

- Only the dispatcher mode is served. The worker mode is reported as unsupported; the classic mode is a plain
  SAPI request and is left to other dispatchers.
- gRPC serves unary calls only: streaming calls are answered `UNIMPLEMENTED`.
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
