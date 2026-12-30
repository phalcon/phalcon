# Contributing to Phalcon

WIP

## Mago

[Mago](https://mago.carthage.software) runs in the CI, next to PHPStan. The configuration is in `resources/mago.toml`.

| Command                 | Function                                                |
|-------------------------|---------------------------------------------------------|
| `composer mago-guard`   | Checks which namespaces each namespace can use          |
| `composer mago-analyze` | Finds type problems that are not in the baseline        |

**If `mago-guard` fails**, remove the dependency, or use a contract from `Phalcon\Contracts`. If the dependency is
necessary, add it to the rule of the namespace in `resources/mago.toml`.

**If `mago-analyze` fails with a new finding**, correct the code. Do not add new findings to the baseline.

**If `mago-analyze` fails because the baseline is out of sync**, you corrected an old finding. Remove its entry:

```sh
vendor/bin/mago --config resources/mago.toml analyze --remove-outdated-baseline-entries --baseline resources/mago-analyzer-baseline.toml
```

**When you update Mago**, the new version can report more findings. Make a new baseline in the same pull request:

```sh
vendor/bin/mago --config resources/mago.toml analyze --generate-baseline --baseline resources/mago-analyzer-baseline.toml
```

Phalcon Team
