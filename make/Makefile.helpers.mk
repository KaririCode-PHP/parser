# ==============================================================================
# KaririCode - Developer Helper Targets
# ==============================================================================

.PHONY: benchmark benchmark-compare benchmark-report profile docs docs-serve \
		install-hooks watch-test server shell info tag release stats loc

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
# DEVELOPMENT HELPERS
# ==============================================================================

install-hooks: ## Install git hooks
	@echo "$(BLUE)→ Installing git hooks...$(RESET)"
	@echo '#!/bin/bash\nmake pre-commit' > .git/hooks/pre-commit
	@chmod +x .git/hooks/pre-commit
	@echo "$(GREEN)✓ Git hooks installed$(RESET)"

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
