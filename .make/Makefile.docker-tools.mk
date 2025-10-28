# ==============================================================================
# KaririCode - Docker Development Tools
# ==============================================================================
#
# Provides convenience targets for running development utilities within the
# specified Docker container for a consistent environment.
#
# Usage:
#   make docker-<tool>
#   make docker-vim CMD="src/MyClass.php" - Edit a file
#
# Author: Walmir Silva <walmir.silva@kariricode.org>
# ==============================================================================

# ==============================================================================
# DOCKER TOOLS TARGETS
# ==============================================================================

.PHONY: docker-htop docker-vim docker-less docker-jq docker-yq docker-lsof docker-strace docker-ip docker-nc

docker-htop: ## Run htop utility in Docker
	@echo "$(BLUE)→ Running htop in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) $(DOCKER_IMAGE) htop

docker-vim: ## Edit files with vim in Docker (usage: make docker-vim CMD="<file>")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-vim CMD='src/file.php'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running vim $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) $(DOCKER_IMAGE) vim $(CMD)

docker-less: ## View files with less in Docker (usage: make docker-less CMD="<file>")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-less CMD='README.md'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running less $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) $(DOCKER_IMAGE) less $(CMD)

docker-jq: ## Run jq utility in Docker (usage: make docker-jq CMD="'.version' composer.json")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-jq CMD=''.version' composer.json'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running jq $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN) $(DOCKER_IMAGE) jq $(CMD)

docker-yq: ## Run yq utility in Docker (usage: make docker-yq CMD="'.services' docker-compose.yml")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-yq CMD=''.services' docker-compose.yml'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running yq $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN) $(DOCKER_IMAGE) yq $(CMD)

docker-lsof: ## Run lsof utility in Docker (usage: make docker-lsof CMD="-i")
	@echo "$(BLUE)→ Running lsof $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) --cap-add=SYS_PTRACE --cap-add=SYS_ADMIN $(DOCKER_IMAGE) lsof $(CMD)

docker-strace: ## Run strace utility in Docker (usage: make docker-strace CMD="<command>")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-strace CMD='php -v'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running strace $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) --cap-add=SYS_PTRACE $(DOCKER_IMAGE) strace $(CMD)

docker-ip: ## Run iproute2 utility in Docker (usage: make docker-ip CMD="addr")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-ip CMD='addr'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running ip $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN) $(DOCKER_IMAGE) ip $(CMD)

docker-nc: ## Run netcat utility in Docker (usage: make docker-nc CMD="-vz localhost 9000")
	@if [ -z "$(CMD)" ]; then \
		echo "$(RED)✗ CMD required. Usage: make docker-nc CMD='-vz localhost 9000'$(RESET)"; \
		exit 1; \
	fi
	@echo "$(BLUE)→ Running netcat $(CMD) in Docker...$(RESET)"
	@$(DOCKOR_RUN_IT) $(DOCKER_IMAGE) nc $(CMD)
