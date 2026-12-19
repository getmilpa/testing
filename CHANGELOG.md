# Changelog

## [0.1.0](https://github.com/getmilpa/testing/compare/v0.2.2...v0.1.0) (2026-12-19)


### Features

* actingAs/actingAsScopes and Laravel-parity TestResponse assertions ([#9](https://github.com/getmilpa/testing/issues/9)) ([bba90bb](https://github.com/getmilpa/testing/commit/bba90bb0ab3d2adc050a5e6e6c0c763d61288bc5))
* add milpa/testing isolated contract-testing harness and fluent assertions ([0087e1d](https://github.com/getmilpa/testing/commit/0087e1d5cf23c2b549d7b6cd0b21318e243cd051))


### Bug Fixes

* **manifest:** upgrade capability briefing, contracts, and metadata ([#7](https://github.com/getmilpa/testing/issues/7)) ([f10661c](https://github.com/getmilpa/testing/commit/f10661cc76d547a4d54256dfc1df28597d4177d0))
* **testing:** accept errorCode and nested error.code in assertRefused ([#2](https://github.com/getmilpa/testing/issues/2)) ([2878412](https://github.com/getmilpa/testing/commit/2878412da313c8fea43b3e922c179849f7742383))
* **testing:** guard runOperation and asArray guidance in capability briefing ([#5](https://github.com/getmilpa/testing/issues/5)) ([8ae72c2](https://github.com/getmilpa/testing/commit/8ae72c29f6c4bbf6a91a86f45fca0f4f85ac9321))
* **testing:** support PSR-7 requests, forms and pre-boot container setup ([#11](https://github.com/getmilpa/testing/issues/11)) ([ee446c1](https://github.com/getmilpa/testing/commit/ee446c1bf9fa55626d8fab161e860787c91374e5))

## [0.2.2](https://github.com/getmilpa/testing/compare/v0.2.1...v0.2.2) (2026-12-19)

### Bug Fixes

* Run the release guard directly when Release Please creates a release and exclude the publishing run from the wait.
* Reject incomplete checks or active workflows when the release guard times out.

## [0.2.1](https://github.com/getmilpa/testing/compare/v0.2.0...v0.2.1) (2026-12-17)

### Bug Fixes

* Send prepared PSR-7 requests through `TestApp::send()`. Explicit request values take precedence over scoped defaults. Use `withCookie()` and `postForm()` for session handling and parsed form input.
* Encode an empty JSON input as `{}` for POST, PUT, PATCH and `delete(..., json: [])`. Nested lists retain their array shape. Calling `delete()` without `json` still sends no body.
* Use `TestApp::boot(configureContainer: ...)` to wire services against the same container the kernel and plugins will receive.

## [0.2.0](https://github.com/getmilpa/testing/compare/v0.1.3...v0.2.0) (2026-12-16)


### Features

* actingAs/actingAsScopes and Laravel-parity TestResponse assertions ([#9](https://github.com/getmilpa/testing/issues/9)) ([bba90bb](https://github.com/getmilpa/testing/commit/bba90bb0ab3d2adc050a5e6e6c0c763d61288bc5))

## [0.1.3](https://github.com/getmilpa/testing/compare/v0.1.2...v0.1.3) (2026-12-16)


### Bug Fixes

* **manifest:** upgrade capability briefing, contracts, and metadata ([#7](https://github.com/getmilpa/testing/issues/7)) ([f10661c](https://github.com/getmilpa/testing/commit/f10661cc76d547a4d54256dfc1df28597d4177d0))

## [0.1.2](https://github.com/getmilpa/testing/compare/v0.1.1...v0.1.2) (2026-12-15)


### Bug Fixes

* **testing:** guard runOperation and asArray guidance in capability briefing ([#5](https://github.com/getmilpa/testing/issues/5)) ([8ae72c2](https://github.com/getmilpa/testing/commit/8ae72c29f6c4bbf6a91a86f45fca0f4f85ac9321))

## [0.1.1](https://github.com/getmilpa/testing/compare/v0.1.0...v0.1.1) (2026-12-15)


### Bug Fixes

* **testing:** accept errorCode and nested error.code in assertRefused ([#2](https://github.com/getmilpa/testing/issues/2)) ([2878412](https://github.com/getmilpa/testing/commit/2878412da313c8fea43b3e922c179849f7742383))

## 0.1.0 (2026-12-14)


### Features

* add milpa/testing isolated contract-testing harness and fluent assertions ([0087e1d](https://github.com/getmilpa/testing/commit/0087e1d5cf23c2b549d7b6cd0b21318e243cd051))
