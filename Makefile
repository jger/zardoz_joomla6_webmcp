.PHONY: default help build clean

# Default target when running 'make' without arguments
default: help

## help: Display this help message
help:
	@echo "Usage: make [target]"
	@echo ""
	@echo "Available commands:"
	@awk '/^[a-zA-Z\-\_0-9]+:/ { \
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

## clean: Remove dist/ directory and build artifacts
clean:
	@rm -rf dist
	@echo "Cleaned dist/ build directory."
