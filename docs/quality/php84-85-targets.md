# PHP 8.4 and 8.5 target checks

This matrix covers the target switches of [Php84CompatibilityRules](../../src/Core/Parser/Php84CompatibilityRules.php) and selected semantic controls. The [8.4](https://www.php.net/manual/en/migration84.new-features.php) and [8.5](https://www.php.net/manual/en/migration85.new-features.php) migration guides define the feature boundary. A complete production-by-production comparison with Zend and the remaining message differences stay under P0-PHP85.

| Construct | 8.4 | 8.5 | 8.6 | Test under tests/Integration |
|---|---|---|---|---|
| Property hook returning a value | Accept | Accept | Supported | TargetVersionCertificationTest, PropertyHookRulesTest |
| Pipe operator | Reject | Accept | Accept | PhpTargetVersionTest, Php85PipeTest |
| Void cast | Reject | Accept | Accept | PhpTargetVersionTest, Php85VoidAndCloneTest |
| Clone with changes | Reject | Accept | Accept | PhpTargetVersionTest, Php85VoidAndCloneTest |
| Final promoted property | Reject | Accept | Accept | PhpTargetVersionTest, Php85PromotionAndNoDiscardTest |
| Attribute on a global constant | Reject | Accept | Accept | PhpTargetVersionTest, Php85ConstantAttributesTest |
| Static closure in a constant | Reject | Accept | Accept | PhpTargetVersionTest, Php85ConstantExpressionTest |
| First-class callable in a constant array | Reject | Accept | Accept | PhpTargetVersionTest, Php85ConstantExpressionTest |
| Integer cast in a constant | Reject | Accept | Accept | PhpTargetVersionTest, Php85ConstantExpressionTest |
| NoDiscard on a void function | Inert | Semantic error | Semantic error | PhpTargetVersionTest, Php85PromotionAndNoDiscardTest |
| new self in a named function outside a class | Semantic error | Semantic error | Semantic error | [ClassNameRulesTest](../../tests/Unit/ClassNameRulesTest.php) |

The cached syntax sequence is 8.5 → 8.4 → 8.5 → 8.6. The semantic scope fixtures use one parser across all targets and compare syntax-only acceptance separately. Target selection on one host does not replace a Zend run on each minor.

## Local evidence

On f796441, PHP 8.4.27, all 19 runtime reference fixtures matched the exit status and fatal message where applicable from `php -n -l` on the prefixed source. The full suite reported 4,392 tests, 188,380 assertions and 48 skips. Rerun `kcode --no-docker test` and compare each source in `ClassNameRulesTest::runtimeReferences()` with the matching Zend CLI. The complete php-src and package corpora still need fresh syntax and semantic runs. Do not extrapolate an aggregate from these fixtures.
