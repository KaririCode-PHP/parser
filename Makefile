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
.PHONY: help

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
# DOCKER CONFIGURATION (Global)
# ==============================================================================

DOCKER_IMAGE := kariricode/php-api-stack:dev
DOCKER_RUN := docker run --rm -v $(PWD):/app -w /app
DOCKER_RUN_IT := docker run --rm -it -v $(PWD):/app -w /app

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
# INCLUDE MODULAR MAKEFILES
# ==============================================================================

MAKE_DIR := .make

# Local project targets
-include $(MAKE_DIR)/Makefile.setup.mk
-include $(MAKE_DIR)/Makefile.qa.mk
-include $(MAKE_DIR)/Makefile.pipeline.mk
-include $(MAKE_DIR)/Makefile.helpers.mk

# Docker CI/QA project targets
-include $(MAKE_DIR)/Makefile.docker-ci.mk

# Docker image lifecycle targets
-include $(MAKE_DIR)/Makefile.docker-image.mk

# Docker generic run/exec targets
-include $(MAKE_DIR)/Makefile.docker-run.mk

# Docker development utility targets
-include $(MAKE_DIR)/Makefile.docker-tools.mk

# ==============================================================================
# HELP SCRIPT (Must be defined before help target)
# ==============================================================================

# Use 'define' for a robust multi-line variable
define AWK_HELP_SCRIPT
BEGIN { \
    FS = ":.*?## "; \
    header_printed = 0; \
} \
/^[a-zA-Z0-9_-]+:.*?## / { \
    if (header_printed == 0) { \
        printf "\n$(BOLD)%s$(RESET)\n", TITLE; \
        header_printed = 1; \
    } \
    printf "  $(CYAN)%-20s$(RESET) %s\n", $$1, $$2; \
}
endef

# ==============================================================================
# HELP TARGET (Must be last to read all included targets)
# ==============================================================================

help: ## Display this help message
	@echo ""
	@echo "$(BOLD)$(CYAN)KaririCode\\Parser - Development Makefile$(RESET)"
	@echo "$(BLUE)═══════════════════════════════════════════════════════════$(RESET)"

	@awk -v TITLE="🚀 Main Pipeline"         '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.pipeline.mk
	@awk -v TITLE="🛠️ Setup & Maintenance"   '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.setup.mk
	@awk -v TITLE="🧪 Quality Assurance (QA)"  '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.qa.mk
	@awk -v TITLE="🧰 Developer Helpers"     '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.helpers.mk
	@awk -v TITLE="🐳 Docker CI/QA"          '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.docker-ci.mk
	@awk -v TITLE="🐳 Docker Runtime"        '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.docker-run.mk
	@awk -v TITLE="🐳 Docker Tools"          '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.docker-tools.mk
	@awk -v TITLE="🐳 Docker Image"          '$(AWK_HELP_SCRIPT)' $(MAKE_DIR)/Makefile.docker-image.mk

	@echo ""
	@echo "$(BOLD)Usage Examples:$(RESET)"
	@echo "  make $(CYAN)install$(RESET)         # Install all dependencies"
	@echo "  make $(CYAN)test$(RESET)            # Run local tests"
	@echo "  make $(CYAN)analyse$(RESET)         # Run static analysis"
	@echo "  make $(CYAN)docker-ci$(RESET)       # Run the full CI pipeline in Docker"
	@echo "  make $(CYAN)docker-shell$(RESET)    # Open an interactive shell in Docker"
	@echo ""
