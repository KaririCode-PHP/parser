# Reproducibility Guide — JIT Engineering Closure

## 1. Exact Revisions & Frozen Corpora

- **Repository:** `https://github.com/KaririCode-PHP/parser`
- **Consolidated `main`:** `8cdc7514949f3f6389925f15efa7ac7439cd536d`
- **Measured production baseline:** `2cc6bcd42005e582de0c08d58eaf505c02a80604`
- **Closure code head:** `f715a77086fe092de2d74a09d66915132c03b9f7` (branch `perf/jit-engineering-closure`)
- **Frozen ADR-021 corpora (SHA-256 digests verified in `evidence-manifest.json`):**
  - `nikic`: `vendor/nikic/php-parser/lib` (`268` files, `515,426` bytes, digest `e78729d4bc5231c85c0a65f72529b6701b0f337aeeac7166c2efd64207759bce`)
  - `own`: `build/perf/own/src` at `e66b3530b8e0c7cf0875a20e13c310af93b0a6c9` (`308` files, `1,319,811` bytes, digest `95cf8d0a6cb102b0847a0f1aa40e63464edbff5d82c144aa76d07bbdd05030a9`)
  - `symfony`: `build/perf/symfony` from `tools/quality/performance-corpus.json` (`360` files, `1,742,147` bytes, digest `176f84da732ae06dff97707ab8a64b3b7b618b4af1225d9951e3217563db624d`)
- **Pinned competitors:**
  - `nikic/php-parser`: `95d3450d7b8421795182fb4e310aa3c949423fa7`
  - `microsoft/tolerant-php-parser`: `v0.1.2`
  - `phpactor/tolerant-php-parser`: `dev-main#e2b5a43cbc6521f14f801ca26a02f385fcee2164`

## 2. Commands to Reproduce Every Gate & Measurement

### Quality, Conformance & Oracle Gates
```bash
composer validate --strict
composer cs-check
composer complexity
composer phpstan
composer psalm
composer test-conformance
composer fuzz-isolated

# Full PHPUnit suite on PHP 8.4, 8.5, 8.6
php   -d memory_limit=1G .kcode/vendor/bin/phpunit
php8.5 -d memory_limit=1G .kcode/vendor/bin/phpunit
php8.6 -d memory_limit=1G .kcode/vendor/bin/phpunit

# Differential, conformance, oracle & streaming memory tools
php tools/quality/lexer-identity.php
php tools/quality/differential.php
php tools/quality/roundtrip.php
php tools/quality/recovery.php 600 2718
php8.6 tools/quality/php86-conformance.php
php8.6 tools/quality/inheritance-oracle.php check
php tools/quality/streaming-memory.php
```

### Changed-Line Mutation Gate (Infection + PCOV)
```bash
php -d memory_limit=1G -d extension=pcov.so -d pcov.enabled=1 -d pcov.directory=src \
  .kcode/vendor/bin/infection \
  --only-covering-test-cases --no-progress --show-mutations=1 \
  --initial-tests-php-options="-d extension=pcov.so -d pcov.enabled=1 -d pcov.directory=src -d memory_limit=1G" \
  --git-diff-lines --git-diff-base=8cdc7514949f3f6389925f15efa7ac7439cd536d --threads=2
```

### Official ADR-021 3-Corpus Instruction Gate
```bash
python3 tools/quality/performance-gate.py measure \
  nikic=vendor/nikic/php-parser/lib \
  own=build/perf/own/src \
  symfony=build/perf/symfony \
  --jobs 2 --out build/perf/instructions.json
python3 tools/quality/performance-gate.py check \
  --baseline tools/quality/performance-baseline.json \
  build/perf/instructions.json
```

### 9-Lane × 4-Engine Competitive Matrix (CI Parity)
```bash
mkdir -p /tmp/perf-competitors/microsoft /tmp/perf-competitors/phpactor
composer require --working-dir=/tmp/perf-competitors/microsoft --no-interaction --prefer-dist microsoft/tolerant-php-parser:0.1.2
echo '{"minimum-stability": "dev", "prefer-stable": true}' > /tmp/perf-competitors/phpactor/composer.json
composer require --working-dir=/tmp/perf-competitors/phpactor --no-interaction --prefer-dist \
  'phpactor/tolerant-php-parser:dev-main#e2b5a43cbc6521f14f801ca26a02f385fcee2164'

for PHP_BIN in /usr/bin/php /usr/bin/php8.5 /usr/bin/php8.6; do
  python3 tools/quality/parser-competition.py --php "$PHP_BIN" --ini opcache.enable_cli=0 --require-fastest \
    --rounds 5 --samples 5 --pin 0 \
    --corpus own=build/perf/own/src --corpus nikic=vendor/nikic/php-parser/lib --corpus symfony=build/perf/symfony \
    --tolerant microsoft=/tmp/perf-competitors/microsoft/vendor/autoload.php \
    --tolerant phpactor=/tmp/perf-competitors/phpactor/vendor/autoload.php
  python3 tools/quality/parser-competition.py --php "$PHP_BIN" --ini opcache.enable_cli=1 --ini opcache.jit=disable --ini opcache.jit_buffer_size=0 --require-fastest \
    --rounds 5 --samples 5 --pin 0 \
    --corpus own=build/perf/own/src --corpus nikic=vendor/nikic/php-parser/lib --corpus symfony=build/perf/symfony \
    --tolerant microsoft=/tmp/perf-competitors/microsoft/vendor/autoload.php \
    --tolerant phpactor=/tmp/perf-competitors/phpactor/vendor/autoload.php
  python3 tools/quality/parser-competition.py --php "$PHP_BIN" --ini opcache.enable_cli=1 --ini opcache.jit=tracing --ini opcache.jit_buffer_size=128M \
    --rounds 5 --samples 5 --pin 0 \
    --corpus own=build/perf/own/src --corpus nikic=vendor/nikic/php-parser/lib --corpus symfony=build/perf/symfony \
    --tolerant microsoft=/tmp/perf-competitors/microsoft/vendor/autoload.php \
    --tolerant phpactor=/tmp/perf-competitors/phpactor/vendor/autoload.php
done
```

### Tracing JIT Instruction Profile (Cachegrind Steady Pass `p1 − p0`)
```bash
for PASS in 0 1; do
  valgrind --tool=cachegrind --cache-sim=no --cachegrind-out-file="kc_p${PASS}.cg" \
    /usr/bin/php -d memory_limit=1G -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M \
    tools/quality/parser-instructions.php kariricode vendor/nikic/php-parser/lib "$PASS"
done
```
