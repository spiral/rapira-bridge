# Changelog

## [0.11.0](https://github.com/spiral/rapira-bridge/compare/0.10.0...0.11.0) (2026-12-21)


### ⚠ BREAKING CHANGES

* serve the Rapira classic and worker modes ([#11](https://github.com/spiral/rapira-bridge/issues/11))
* **deps:** the worker mode is no longer reported as unsupported; without `HttpBootloader` it fails with a hint which bootloader to add.

### Features

* serve the Rapira classic and worker modes ([#11](https://github.com/spiral/rapira-bridge/issues/11)) ([55018b1](https://github.com/spiral/rapira-bridge/commit/55018b1274fbdb37ed65062a57f60f96ab9fb7df))


### Documentation

* document tracing with spiral/otel-bridge through the Rapira host ([#15](https://github.com/spiral/rapira-bridge/issues/15)) ([45c1799](https://github.com/spiral/rapira-bridge/commit/45c17994d5a53ed7c8d0dad231eb956c0e44f753))


### Build System

* **deps:** update rapira to 0.11 ([55018b1](https://github.com/spiral/rapira-bridge/commit/55018b1274fbdb37ed65062a57f60f96ab9fb7df))

## 0.10.0 (2026-12-05)


### Features

* **bootloader:** report the unsupported worker mode ([1481f85](https://github.com/spiral/rapira-bridge/commit/1481f85d8e43f6efc6fb8893fd1ef1d27a1aa54c))
* **deps:** add spiral/dumper package version 3.3 ([bbf59c6](https://github.com/spiral/rapira-bridge/commit/bbf59c648a58205768a11862c1d2cbf9089d9e13))
* **http:** serve HTTP in Rapira dispatcher mode ([35aa928](https://github.com/spiral/rapira-bridge/commit/35aa928e1fcbcde9a3cf63955bc6f6e105a0bbd3))


### Bug Fixes

* **bootloader:** register the fallback dispatcher after the dispatchers added in bootstrapped callbacks ([1481f85](https://github.com/spiral/rapira-bridge/commit/1481f85d8e43f6efc6fb8893fd1ef1d27a1aa54c))
* **http:** declare the body length of HEAD and 304 responses ([58f0632](https://github.com/spiral/rapira-bridge/commit/58f0632c9cef24c8654490498e3ba8e3df1e3e5d))
* **http:** keep the exchange out of exception traces ([2ea3626](https://github.com/spiral/rapira-bridge/commit/2ea3626a3c881b2bfab72ca77572746bce5f79e4))
* **http:** keep the worker serving when the error response cannot be rendered ([58f0632](https://github.com/spiral/rapira-bridge/commit/58f0632c9cef24c8654490498e3ba8e3df1e3e5d))
* **http:** match the HEAD method case-sensitively ([2ea3626](https://github.com/spiral/rapira-bridge/commit/2ea3626a3c881b2bfab72ca77572746bce5f79e4))


### Documentation

* align the README header and badges with the shared layout ([#5](https://github.com/spiral/rapira-bridge/issues/5)) ([e0cb27f](https://github.com/spiral/rapira-bridge/commit/e0cb27f29793ec06b6b57635119a1d342faf3690))
* describe HEAD handling and the limitations ([3b1789f](https://github.com/spiral/rapira-bridge/commit/3b1789f67632a9ec4288182374f2e75f8eed6e1d))
* describe installation and usage ([51b7d21](https://github.com/spiral/rapira-bridge/commit/51b7d21160c3323470c64e950a1b5b55833bfb51))


### Dependencies

* require PSR-7 and PSR-17 implementations ([826a46d](https://github.com/spiral/rapira-bridge/commit/826a46db84cc1f930fb40c17a18efd5b4d7dd01a))

## Changelog
