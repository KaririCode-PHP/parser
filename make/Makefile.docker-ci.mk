# ==============================================================================
# KaririCode - Docker CI/QA Targets
# ==============================================================================
#
# Provides targets for running the project's CI/QA pipeline within the
# specified Docker container for an isolated, consistent environment.
#
# Usage:
#   make docker-test
#   make docker-ci
#
# Author: Walmir Silva <walmir.silva@kariricode.org>
# ==============================================================================

# ==============================================================================
# DOCKER CI/QA TARGETS
# ==============================================================================

.PHONY: docker-test docker-test-unit docker-coverage docker-analyse \
		docker-phpstan docker-psalm docker-cs-check docker-cs-fix \
		docker-format docker-lint docker-ci docker-ci-full docker-benchmark

docker-test: ## Run tests in Docker
	@echo "$(BLUE)→ Running tests in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make test
	@echo "$(GREEN)✓ Docker tests complete$(RESET)"

docker-test-unit: ## Run unit tests in Docker
	@echo "$(BLUE)→ Running unit tests in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make test-unit

docker-coverage: ## Generate coverage in Docker
	@echo "$(BLUE)→ Generating coverage in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make coverage
	@echo "$(GREEN)✓ Coverage report: $(COVERAGE_DIR)/html/index.html$(RESET)"

docker-analyse: ## Run static analysis in Docker
	@echo "$(BLUE)→ Running analysis in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make analyse
	@echo "$(GREEN)✓ Docker analysis complete$(RESET)"

docker-phpstan: ## Run PHPStan in Docker
	@echo "$(BLUE)→ Running PHPStan in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make phpstan

docker-psalm: ## Run Psalm in Docker
	@echo "$(BLUE)→ Running Psalm in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make psalm

docker-cs-check: ## Check coding standards in Docker
	@echo "$(BLUE)→ Checking coding standards in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make cs-check

docker-cs-fix: ## Fix coding standards in Docker
	@echo "$(BLUE)→ Fixing coding standards in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make cs-fix

docker-format: ## Format code in Docker
	@echo "$(BLUE)→ Formatting code in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make format

docker-lint: ## Lint PHP files in Docker
	@echo "$(BLUE)→ Linting PHP files in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make lint

docker-ci: ## Run CI pipeline in Docker
	@echo "$(BOLD)$(CYAN)╔════════════════════════════════════════════════════════╗$(RESET)"
	@echo "$(BOLD)$(CYAN)║        Docker CI Pipeline (Isolated Environment)       ║$(RESET)"
	@echo "$(BOLD)$(CYAN)╚════════════════════════════════════════════════════════╝$(RESET)"
	@echo ""
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make ci
	@echo ""
	@echo "$(BOLD)$(GREEN)✓ Docker CI pipeline completed$(RESET)"

docker-ci-full: ## Run full CI pipeline in Docker
	@echo "$(BOLD)$(CYAN)╔════════════════════════════════════════════════════════╗$(RESET)"
	@echo "$(BOLD)$(CYAN)║     Docker Full CI Pipeline (Isolated Environment)     ║$(RESET)"
	@echo "$(BOLD)$(CYAN)╚════════════════════════════════════════════════════════╝$(RESET)"
	@echo ""
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make ci-full
	@echo ""
	@echo "$(BOLD)$(GREEN)✓ Docker full CI pipeline completed$(RESET)"

docker-benchmark: ## Run benchmarks in Docker
	@echo "$(BLUE)→ Running benchmarks in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) make benchmark
