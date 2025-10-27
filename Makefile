# ==============================================================================
# KaririCode\Parser - Professional Development Makefile
# ==============================================================================
#
# A comprehensive Makefile for PHP development workflow automation.
# Supports testing, analysis, formatting, benchmarking, and CI/CD operations.
#
# Usage:
#   make <target>
#   make help     - Display all available targets
#
# Author: Walmir Silva <walmir.silva@kariricode.org>
# URL: https://github.com/KaririCode-Framework/kariricode-parser
# ==============================================================================

.DEFAULT_GOAL := help
.PHONY: help install update test coverage analyse lint format benchmark clean ci cd release

# ==============================================================================
# INCLUDE MODULAR MAKEFILES
# ==============================================================================

-include Makefile.docker

# ==============================================================================
# COLORS & FORMATTING
# ==============================================================================

RESET   := \033[0m
BOLD    := \033[1m
RED     := \033[31m
GREEN   := \033[32m
YELLOW  := \033[33m
BLUE    := \033[34m
MAGENTA := \033[35m
CYAN    := \033[36m

# ==============================================================================
# CONFIGURATION
# ==============================================================================

# Composer binary
COMPOSER := $(shell which composer)
ifeq ($(COMPOSER),)
	COMPOSER := php composer.phar
endif

# PHP binary
PHP := $(shell which php)
ifeq ($(PHP),)
	$(error PHP not found in PATH)
endif

# Project directories
SRC_DIR := src
TEST_DIR := tests
BENCHMARK_DIR := benchmarks
BUILD_DIR := build
COVERAGE_DIR := coverage
REPORTS_DIR := reports
CACHE_DIR := var/cache

# PHP minimum version check
PHP_VERSION := $(shell $(PHP) -r 'echo PHP_VERSION;')
PHP_MIN_VERSION := 8.4.0
PHP_VERSION_CHECK := $(shell printf '%s\n%s' "$(PHP_MIN_VERSION)" "$(PHP_VERSION)" | sort -V | head -n1)

# Vendor binary paths
VENDOR_BIN := vendor/bin
PHPUNIT := $(VENDOR_BIN)/phpunit
PHPSTAN := $(VENDOR_BIN)/phpstan
PSALM := $(VENDOR_BIN)/psalm
PHPCS := $(VENDOR_BIN)/phpcs
PHPCBF := $(VENDOR_BIN)/phpcbf
PHP_CS_FIXER := $(VENDOR_BIN)/php-cs-fixer
INFECTION := $(VENDOR_BIN)/infection
PHPBENCH := $(VENDOR_BIN)/phpbench

# ==============================================================================
# HELP TARGET
# ==============================================================================

help: ## Display this help message
	@echo ""
	@echo "$(BOLD)$(CYAN)KaririCode\\Parser - Development Makefile$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"
	@echo ""
	@echo "$(BOLD)Available targets:$(RESET)"
	@echo ""
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z_-]+:.*?## / {printf "  $(CYAN)%-20s$(RESET) %s\n", $$1, $$2}' $(MAKEFILE_LIST)
	@echo ""
	@echo "$(BOLD)Example usage:$(RESET)"
	@echo "  make install        # Install dependencies"
	@echo "  make test           # Run tests"
	@echo "  make analyse        # Run static analysis"
	@echo "  make ci             # Run full CI pipeline"
	@echo ""

# ==============================================================================
# SETUP & INSTALLATION
# ==============================================================================

check-php: ## Check PHP version requirement
	@echo "$(BLUE)→ Checking PHP version...$(RESET)"
	@if [ "$(PHP_VERSION_CHECK)" != "$(PHP_MIN_VERSION)" ]; then \
		echo "$(RED)✗ PHP $(PHP_MIN_VERSION)+ required, found $(PHP_VERSION)$(RESET)"; \
		exit 1; \
	fi
	@echo "$(GREEN)✓ PHP version $(PHP_VERSION) OK$(RESET)"

install: check-php ## Install dependencies
	@echo "$(BLUE)→ Installing Composer dependencies...$(RESET)"
	@if ! $(COMPOSER) validate --no-check-publish 2>/dev/null; then \
		echo "$(YELLOW)⚠ composer.lock outdated, updating dependencies...$(RESET)"; \
		$(COMPOSER) update --with-all-dependencies --no-interaction --prefer-dist --optimize-autoloader; \
	else \
		$(COMPOSER) install --no-interaction --prefer-dist --optimize-autoloader; \
	fi
	@$(MAKE) verify-install
	@echo "$(GREEN)✓ Installation complete$(RESET)"

install-dev: check-php ## Install dependencies with dev tools
	@echo "$(BLUE)→ Installing Composer dependencies (dev mode)...$(RESET)"
	@$(COMPOSER) install --no-interaction --prefer-dist
	@$(MAKE) verify-install
	@echo "$(GREEN)✓ Development installation complete$(RESET)"

fresh-install: check-php ## Fresh install (removes lock file)
	@echo "$(BLUE)→ Removing composer.lock...$(RESET)"
	@rm -f composer.lock
	@echo "$(BLUE)→ Installing fresh dependencies...$(RESET)"
	@$(COMPOSER) install --no-interaction --prefer-dist --optimize-autoloader
	@$(MAKE) verify-install
	@echo "$(GREEN)✓ Fresh installation complete$(RESET)"

update: ## Update dependencies
	@echo "$(BLUE)→ Updating Composer dependencies...$(RESET)"
	@$(COMPOSER) update --with-all-dependencies --no-interaction --prefer-dist --optimize-autoloader
	@echo "$(GREEN)✓ Dependencies updated$(RESET)"

verify-install: ## Verify installation
	@echo "$(BLUE)→ Verifying installation...$(RESET)"
	@test -f vendor/autoload.php || (echo "$(RED)✗ Autoloader not found$(RESET)" && exit 1)
	@test -f $(PHPUNIT) || (echo "$(RED)✗ PHPUnit not found$(RESET)" && exit 1)
	@test -f $(PHPSTAN) || (echo "$(RED)✗ PHPStan not found$(RESET)" && exit 1)
	@echo "$(GREEN)✓ Installation verified$(RESET)"

# ==============================================================================
# TESTING
# ==============================================================================

test: ## Run PHPUnit tests
	@echo "$(BLUE)→ Running tests...$(RESET)"
	@$(PHPUNIT) --colors=always --testdox
	@echo "$(GREEN)✓ Tests passed$(RESET)"

test-unit: ## Run unit tests only
	@echo "$(BLUE)→ Running unit tests...$(RESET)"
	@$(PHPUNIT) --colors=always --testdox --testsuite=Unit
	@echo "$(GREEN)✓ Unit tests passed$(RESET)"

test-integration: ## Run integration tests only
	@echo "$(BLUE)→ Running integration tests...$(RESET)"
	@$(PHPUNIT) --colors=always --testdox --testsuite=Integration
	@echo "$(GREEN)✓ Integration tests passed$(RESET)"

test-functional: ## Run functional tests only
	@echo "$(BLUE)→ Running functional tests...$(RESET)"
	@$(PHPUNIT) --colors=always --testdox --testsuite=Functional
	@echo "$(GREEN)✓ Functional tests passed$(RESET)"

coverage: ## Generate code coverage report
	@echo "$(BLUE)→ Generating code coverage report...$(RESET)"
	@mkdir -p $(COVERAGE_DIR)
	@XDEBUG_MODE=coverage $(PHPUNIT) --coverage-html $(COVERAGE_DIR)/html \
		--coverage-clover $(COVERAGE_DIR)/clover.xml \
		--coverage-text=$(COVERAGE_DIR)/coverage.txt
	@echo "$(GREEN)✓ Coverage report generated: $(COVERAGE_DIR)/html/index.html$(RESET)"

coverage-text: ## Show coverage in terminal
	@echo "$(BLUE)→ Generating text coverage...$(RESET)"
	@XDEBUG_MODE=coverage $(PHPUNIT) --coverage-text

mutation: ## Run mutation testing
	@echo "$(BLUE)→ Running mutation tests...$(RESET)"
	@mkdir -p $(CACHE_DIR)/infection
	@XDEBUG_MODE=coverage $(INFECTION) --threads=4 --min-msi=80 --min-covered-msi=90 --show-mutations
	@echo "$(GREEN)✓ Mutation testing complete$(RESET)"

mutation-report: ## Generate mutation testing report
	@echo "$(BLUE)→ Generating mutation report...$(RESET)"
	@XDEBUG_MODE=coverage $(INFECTION) --threads=4 --min-msi=80 --min-covered-msi=90 \
		--log-verbosity=all --show-mutations
	@echo "$(GREEN)✓ Report generated: infection.html$(RESET)"

# ==============================================================================
# STATIC ANALYSIS
# ==============================================================================

analyse: ## Run all static analysis tools
	@echo "$(BLUE)→ Running static analysis...$(RESET)"
	@$(MAKE) phpstan
	@$(MAKE) psalm
	@$(MAKE) cs-check
	@echo "$(GREEN)✓ All analysis passed$(RESET)"

phpstan: ## Run PHPStan analysis
	@echo "$(BLUE)→ Running PHPStan...$(RESET)"
	@mkdir -p $(CACHE_DIR)/phpstan
	@if [ -n "$$(find $(SRC_DIR) -name '*.php' 2>/dev/null)" ]; then \
		$(PHPSTAN) analyse $(SRC_DIR) --level=max --memory-limit=512M; \
		echo "$(GREEN)✓ PHPStan analysis passed$(RESET)"; \
	else \
		echo "$(YELLOW)⚠ No PHP files found in $(SRC_DIR), skipping PHPStan$(RESET)"; \
	fi

phpstan-baseline: ## Generate PHPStan baseline
	@echo "$(BLUE)→ Generating PHPStan baseline...$(RESET)"
	@$(PHPSTAN) analyse $(SRC_DIR) --level=max --generate-baseline
	@echo "$(GREEN)✓ Baseline generated: phpstan-baseline.neon$(RESET)"

psalm: ## Run Psalm analysis
	@echo "$(BLUE)→ Running Psalm...$(RESET)"
	@$(PSALM) --show-info=true --stats --no-cache
	@echo "$(GREEN)✓ Psalm analysis passed$(RESET)"

psalm-baseline: ## Generate Psalm baseline
	@echo "$(BLUE)→ Generating Psalm baseline...$(RESET)"
	@$(PSALM) --set-baseline=psalm-baseline.xml
	@echo "$(GREEN)✓ Baseline generated: psalm-baseline.xml$(RESET)"

psalm-taint: ## Run Psalm taint analysis
	@echo "$(BLUE)→ Running Psalm taint analysis...$(RESET)"
	@$(PSALM) --taint-analysis
	@echo "$(GREEN)✓ Taint analysis complete$(RESET)"

# ==============================================================================
# CODE STYLE & FORMATTING
# ==============================================================================

cs-check: ## Check coding standards (PHPCS)
	@echo "$(BLUE)→ Checking coding standards...$(RESET)"
	@$(PHPCS) --standard=phpcs.xml --colors $(SRC_DIR) $(TEST_DIR)
	@echo "$(GREEN)✓ Coding standards check passed$(RESET)"

cs-fix: ## Fix coding standards violations (PHPCBF)
	@echo "$(BLUE)→ Fixing coding standards...$(RESET)"
	@$(PHPCBF) --standard=phpcs.xml $(SRC_DIR) $(TEST_DIR)
	@echo "$(GREEN)✓ Coding standards fixed$(RESET)"

format: ## Format code with PHP-CS-Fixer
	@echo "$(BLUE)→ Formatting code...$(RESET)"
	@$(PHP_CS_FIXER) fix --config=.php-cs-fixer.php --verbose --diff
	@echo "$(GREEN)✓ Code formatted$(RESET)"

format-dry: ## Show formatting changes without applying
	@echo "$(BLUE)→ Dry-run code formatting...$(RESET)"
	@$(PHP_CS_FIXER) fix --config=.php-cs-fixer.php --verbose --diff --dry-run

lint: ## Lint PHP files for syntax errors
	@echo "$(BLUE)→ Linting PHP files...$(RESET)"
	@find $(SRC_DIR) $(TEST_DIR) -name "*.php" -print0 | xargs -0 -n1 $(PHP) -l > /dev/null
	@echo "$(GREEN)✓ All PHP files are valid$(RESET)"

# ==============================================================================
# BENCHMARKING & PERFORMANCE
# ==============================================================================

benchmark: ## Run performance benchmarks
	@echo "$(BLUE)→ Running benchmarks...$(RESET)"
	@mkdir -p $(BUILD_DIR)/benchmarks
	@$(PHPBENCH) run --report=default --progress=dots
	@echo "$(GREEN)✓ Benchmarks complete$(RESET)"

benchmark-compare: ## Compare benchmarks against main branch
	@echo "$(BLUE)→ Running comparative benchmarks...$(RESET)"
	@$(PHPBENCH) run --report=default --ref=main
	@echo "$(GREEN)✓ Comparative benchmarks complete$(RESET)"

benchmark-report: ## Generate detailed benchmark report
	@echo "$(BLUE)→ Generating benchmark report...$(RESET)"
	@$(PHPBENCH) run --report=aggregate --output=html --output-file=$(BUILD_DIR)/benchmarks/report.html
	@echo "$(GREEN)✓ Report generated: $(BUILD_DIR)/benchmarks/report.html$(RESET)"

profile: ## Profile code execution
	@echo "$(BLUE)→ Profiling code...$(RESET)"
	@echo "$(YELLOW)⚠ Profiling requires XDebug or Blackfire$(RESET)"
	@XDEBUG_MODE=profile $(PHP) -dxdebug.output_dir=./profile ./profile.php

# ==============================================================================
# DOCUMENTATION
# ==============================================================================

docs: ## Generate API documentation
	@echo "$(BLUE)→ Generating documentation...$(RESET)"
	@echo "$(YELLOW)⚠ Documentation generation requires phpDocumentor$(RESET)"
	@echo "$(CYAN)Install: composer global require phpdocumentor/phpdocumentor$(RESET)"

docs-serve: ## Serve documentation locally
	@echo "$(BLUE)→ Serving documentation...$(RESET)"
	@cd docs && php -S localhost:8000

# ==============================================================================
# CLEANUP
# ==============================================================================

clean: ## Clean build artifacts and caches
	@echo "$(BLUE)→ Cleaning build artifacts...$(RESET)"
	@rm -rf $(BUILD_DIR)
	@rm -rf $(COVERAGE_DIR)
	@rm -rf $(REPORTS_DIR)
	@rm -rf $(CACHE_DIR)
	@rm -rf .phpunit.cache
	@rm -rf .phpunit.result.cache
	@rm -rf .php-cs-fixer.cache
	@rm -f infection.log infection.html
	@echo "$(GREEN)✓ Clean complete$(RESET)"

clean-all: clean ## Clean everything including vendor
	@echo "$(BLUE)→ Removing vendor directory...$(RESET)"
	@rm -rf vendor
	@rm -f composer.lock
	@echo "$(GREEN)✓ Deep clean complete$(RESET)"

# ==============================================================================
# QUALITY CHECKS
# ==============================================================================

check: lint analyse test ## Run all quality checks
	@echo "$(GREEN)✓ All quality checks passed$(RESET)"

validate: ## Validate composer.json
	@echo "$(BLUE)→ Validating composer.json...$(RESET)"
	@$(COMPOSER) validate --strict --no-check-publish
	@echo "$(GREEN)✓ composer.json is valid$(RESET)"

security: ## Check for security vulnerabilities
	@echo "$(BLUE)→ Checking for security vulnerabilities...$(RESET)"
	@if $(COMPOSER) audit --no-dev --locked 2>&1 | grep -q "security vulnerability"; then \
		echo "$(RED)✗ Security vulnerabilities found$(RESET)"; \
		$(COMPOSER) audit --no-dev --locked; \
		exit 1; \
	elif $(COMPOSER) audit --no-dev --locked 2>&1 | grep -q "abandoned"; then \
		echo "$(YELLOW)⚠ Found abandoned packages (informational only):$(RESET)"; \
		$(COMPOSER) audit --no-dev --locked || true; \
		echo "$(GREEN)✓ No security vulnerabilities found$(RESET)"; \
	else \
		echo "$(GREEN)✓ No security vulnerabilities found$(RESET)"; \
	fi

security-strict: ## Check for security vulnerabilities (strict mode)
	@echo "$(BLUE)→ Checking for security vulnerabilities (strict)...$(RESET)"
	@$(COMPOSER) audit
	@echo "$(GREEN)✓ No security vulnerabilities or abandoned packages$(RESET)"

outdated: ## Check for outdated dependencies
	@echo "$(BLUE)→ Checking for outdated dependencies...$(RESET)"
	@$(COMPOSER) outdated --direct

# ==============================================================================
# CI/CD PIPELINE
# ==============================================================================

ci: ## Run CI pipeline (fast checks)
	@echo "$(BOLD)$(CYAN)╔════════════════════════════════════════════════════════╗$(RESET)"
	@echo "$(BOLD)$(CYAN)║           KaririCode\\Parser CI Pipeline               ║$(RESET)"
	@echo "$(BOLD)$(CYAN)╚════════════════════════════════════════════════════════╝$(RESET)"
	@echo ""
	@$(MAKE) check-php
	@$(MAKE) lint
	@$(MAKE) cs-check
	@$(MAKE) phpstan
	@$(MAKE) psalm
	@$(MAKE) test
	@echo ""
	@echo "$(BOLD)$(GREEN)✓ CI pipeline completed successfully$(RESET)"

ci-full: ## Run full CI pipeline (with coverage)
	@echo "$(BOLD)$(CYAN)╔════════════════════════════════════════════════════════╗$(RESET)"
	@echo "$(BOLD)$(CYAN)║        KaririCode\\Parser Full CI Pipeline             ║$(RESET)"
	@echo "$(BOLD)$(CYAN)╚════════════════════════════════════════════════════════╝$(RESET)"
	@echo ""
	@$(MAKE) check-php
	@$(MAKE) validate
	@$(MAKE) security
	@$(MAKE) lint
	@$(MAKE) cs-check
	@$(MAKE) phpstan
	@$(MAKE) psalm
	@$(MAKE) test
	@$(MAKE) coverage
	@$(MAKE) mutation
	@echo ""
	@echo "$(BOLD)$(GREEN)✓ Full CI pipeline completed successfully$(RESET)"

cd: ## Run CD pipeline (release preparation)
	@echo "$(BOLD)$(CYAN)╔════════════════════════════════════════════════════════╗$(RESET)"
	@echo "$(BOLD)$(CYAN)║        KaririCode\\Parser CD Pipeline                  ║$(RESET)"
	@echo "$(BOLD)$(CYAN)╚════════════════════════════════════════════════════════╝$(RESET)"
	@echo ""
	@$(MAKE) ci-full
	@$(MAKE) benchmark
	@echo ""
	@echo "$(BOLD)$(GREEN)✓ CD pipeline completed - Ready for release$(RESET)"

# ==============================================================================
# GIT HOOKS
# ==============================================================================

pre-commit: ## Run pre-commit checks
	@echo "$(BLUE)→ Running pre-commit checks...$(RESET)"
	@$(MAKE) format
	@$(MAKE) lint
	@$(MAKE) analyse
	@$(MAKE) test-unit
	@echo "$(GREEN)✓ Pre-commit checks passed$(RESET)"

install-hooks: ## Install git hooks
	@echo "$(BLUE)→ Installing git hooks...$(RESET)"
	@echo '#!/bin/bash\nmake pre-commit' > .git/hooks/pre-commit
	@chmod +x .git/hooks/pre-commit
	@echo "$(GREEN)✓ Git hooks installed$(RESET)"

# ==============================================================================
# DEVELOPMENT HELPERS
# ==============================================================================

watch-test: ## Watch files and run tests on change
	@echo "$(BLUE)→ Watching for changes...$(RESET)"
	@while true; do \
		inotifywait -r -e modify $(SRC_DIR) $(TEST_DIR) 2>/dev/null && \
		clear && \
		$(MAKE) test; \
	done

server: ## Start PHP development server
	@echo "$(BLUE)→ Starting PHP development server...$(RESET)"
	@echo "$(CYAN)→ Server running at http://localhost:8080$(RESET)"
	@$(PHP) -S localhost:8080 -t public

shell: ## Open interactive PHP shell
	@$(PHP) -a

info: ## Show PHP and project information
	@echo "$(BOLD)$(CYAN)Project Information$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"
	@echo "PHP Version:        $(PHP_VERSION)"
	@echo "PHP Binary:         $(PHP)"
	@echo "Composer:           $(COMPOSER)"
	@echo "Project Directory:  $(shell pwd)"
	@echo "Source Directory:   $(SRC_DIR)"
	@echo "Test Directory:     $(TEST_DIR)"
	@echo ""
	@echo "$(BOLD)$(CYAN)Installed Tools$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"
	@test -f $(PHPUNIT) && echo "PHPUnit:            ✓" || echo "PHPUnit:            ✗"
	@test -f $(PHPSTAN) && echo "PHPStan:            ✓" || echo "PHPStan:            ✗"
	@test -f $(PSALM) && echo "Psalm:              ✓" || echo "Psalm:              ✗"
	@test -f $(PHPCS) && echo "PHPCS:              ✓" || echo "PHPCS:              ✗"
	@test -f $(PHP_CS_FIXER) && echo "PHP-CS-Fixer:       ✓" || echo "PHP-CS-Fixer:       ✗"
	@test -f $(INFECTION) && echo "Infection:          ✓" || echo "Infection:          ✗"
	@test -f $(PHPBENCH) && echo "PHPBench:           ✓" || echo "PHPBench:           ✗"

# ==============================================================================
# RELEASE MANAGEMENT
# ==============================================================================

tag: ## Create a new git tag (usage: make tag VERSION=1.0.0)
	@if [ -z "$(VERSION)" ]; then \
		echo "$(RED)✗ VERSION is required. Usage: make tag VERSION=1.0.0$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Creating tag v$(VERSION)...$(RESET)"
	@git tag -a "v$(VERSION)" -m "Release v$(VERSION)"
	@git push origin "v$(VERSION)"
	@echo "$(GREEN)✓ Tag v$(VERSION) created and pushed$(RESET)"

release: cd ## Prepare release (run full CD pipeline)
	@echo "$(BOLD)$(GREEN)✓ Release preparation complete$(RESET)"
	@echo ""
	@echo "$(CYAN)Next steps:$(RESET)"
	@echo "  1. Update CHANGELOG.md"
	@echo "  2. Update version in composer.json"
	@echo "  3. Commit changes"
	@echo "  4. Run: make tag VERSION=X.Y.Z"
	@echo "  5. Push to GitHub"
	@echo "  6. Create GitHub release"

# ==============================================================================
# STATS & METRICS
# ==============================================================================

stats: ## Show project statistics
	@echo "$(BOLD)$(CYAN)Project Statistics$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"
	@echo "Total PHP files:    $$(find $(SRC_DIR) -name '*.php' | wc -l)"
	@echo "Total test files:   $$(find $(TEST_DIR) -name '*.php' | wc -l)"
	@echo "Lines of code:      $$(find $(SRC_DIR) -name '*.php' -exec cat {} \; | wc -l)"
	@echo "Lines of tests:     $$(find $(TEST_DIR) -name '*.php' -exec cat {} \; | wc -l)"
	@echo ""
	@echo "$(BOLD)$(CYAN)Directory Sizes$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"
	@du -sh $(SRC_DIR) 2>/dev/null || true
	@du -sh $(TEST_DIR) 2>/dev/null || true
	@du -sh vendor 2>/dev/null || true

loc: ## Count lines of code
	@echo "$(BLUE)→ Counting lines of code...$(RESET)"
	@find $(SRC_DIR) -name '*.php' -exec wc -l {} \; | awk '{sum += $$1} END {print "Source: " sum " lines"}'
	@find $(TEST_DIR) -name '*.php' -exec wc -l {} \; | awk '{sum += $$1} END {print "Tests:  " sum " lines"}'
