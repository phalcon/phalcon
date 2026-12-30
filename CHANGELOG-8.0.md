# Changelog

All notable changes are documented here. The format is based on [Keep a Changelog][keep_a_changelog] and this project adheres to [Semantic Versioning][semantic_versioning].

## [8.0.0alpha1](https://github.com/phalcon/phalcon/releases/tag/vx.x.x) (xxxx-xx-xx)

### Changed

- `Phalcon\Auth\Guard\Session`, `Phalcon\Encryption\Security\JWT\Validator` and `Phalcon\Logger\AbstractLogger` now accept `Phalcon\Contracts\Time\Clock\Clock`. [#17879](https://github.com/phalcon/cphalcon/issues/17879)

### Added

- Added `Phalcon\Contracts\Time\Clock\Clock`, the contract for clocks. `Phalcon\Time\Clock\FrozenClock` and `Phalcon\Time\Clock\SystemClock` implement it. [#17879](https://github.com/phalcon/cphalcon/issues/17879)

### Fixed

### Removed

- `Phalcon\Time\Clock\ClockInterface`. Use `Phalcon\Contracts\Time\Clock\Clock`. [#17879](https://github.com/phalcon/cphalcon/issues/17879)

### Upgrade Notes

- If your code uses `Phalcon\Time\Clock\ClockInterface`, change it to `Phalcon\Contracts\Time\Clock\Clock`. The `now()` method is the same. [#17879](https://github.com/phalcon/cphalcon/issues/17879)

[keep_a_changelog]: https://keepachangelog.com/en/1.1.0/
[semantic_versioning]: https://semver.org/spec/v2.0.0.html
