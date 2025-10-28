# ==============================================================================
# KaririCode - Docker Run Targets
# ==============================================================================
#
# Provides generic entrypoints for running commands or interactive shells
# within the specified Docker container.
#
# Usage:
#   make docker-shell
#   make docker-composer CMD="install"
#
# Author: Walmir Silva <walmir.silva@kariricode.org>
# ==============================================================================

# ==============================================================================
# DOCKER RUN TARGETS
# ==============================================================================

.PHONY: docker-shell docker-composer docker-php

docker-shell: ## Open interactive shell in Docker
	@echo "$(BLUE)→ Opening Docker shell ($(DOCKER_IMAGE))...$(RESET)"
	@$(DOCKER_RUN_IT) $(DOCKER_IMAGE) /bin/bash

docker-composer: ## Run composer in Docker (usage: make docker-composer CMD="install")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-composer CMD='install'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running composer $(CMD) in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) composer $(CMD)

docker-php: ## Run PHP command in Docker (usage: make docker-php CMD="-v")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-php CMD='-v'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running php $(CMD) in Docker...$(RESET)"
	@$(DOCKER_RUN) $(DOCKER_IMAGE) php $(CMD)
