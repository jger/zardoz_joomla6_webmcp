.PHONY: default help build clean version test test-integration test-fixtures

# Default target when running 'make' without arguments
default: help

## help: Display this help message
help:
	@echo "Usage: make [target]"
	@echo ""
	@echo "Available commands:"
	@awk '/^[a-zA-Z0-9_-]+:/ { \
		helpMessage = match(lastLine, /^## (.*)/); \
		if (helpMessage) { \
			helpCommand = substr($$1, 0, index($$1, ":")-1); \
			helpSub = substr(lastLine, RSTART + 3, RLENGTH - 3); \
			printf "  \033[36m%-15s\033[0m %s\n", helpCommand, helpSub; \
		} \
	} \
	{ lastLine = $$0 }' $(MAKEFILE_LIST)

## build: Package the plugin into an installable Joomla extension ZIP archive
build:
	@chmod +x build.sh
	@./build.sh

## version: Set the release version everywhere (usage: make version V=1.2.3)
version:
	@test -n "$(V)" || (echo "Usage: make version V=1.2.3" && exit 1)
	@chmod +x version.sh
	@./version.sh $(V)

## test: Run the fast checks (no docker required)
test: test-fixtures

## test-fixtures: Verify the annotation assertions against recorded fixtures
test-fixtures:
	@python3 tests/integration/assert_annotations.py \
		--enabled tests/integration/fixtures/enabled.html \
		--disabled tests/integration/fixtures/disabled.html
	@if python3 tests/integration/assert_annotations.py \
		--enabled tests/integration/fixtures/disabled.html \
		--disabled tests/integration/fixtures/disabled.html >/dev/null 2>&1; then \
		echo "ERROR: assertions passed on un-annotated HTML"; exit 1; \
	fi
	@echo "Assertions reject un-annotated HTML as expected."

## test-integration: Install the plugin on a throwaway Joomla site and check it (needs docker)
test-integration:
	@bash tests/integration/run.sh

## clean: Remove dist/ directory and build artifacts
clean:
	@rm -rf dist tests/integration/artifacts
	@echo "Cleaned dist/ build directory."
