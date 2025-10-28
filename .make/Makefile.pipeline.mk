# ==============================================================================
# KaririCode - CI/CD Pipeline & Orchestration Targets
# ==============================================================================

.PHONY: check ci ci-full cd pre-commit

# ==============================================================================
# QUALITY CHECKS (Local)
# ==============================================================================

check: lint analyse test ## Run all quality checks
	@echo "$(GREEN)✓ All quality checks passed$(RESET)"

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
