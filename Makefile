.DEFAULT_GOAL := help
SHELL=/bin/bash
COMPOSER_ROOT=composer
TEST_DIRECTORY=tests/TestApplication
CONSOLE=vendor/bin/console
COMPOSER=composer
SYLIUS_VERSION=2.1.0
SYMFONY_VERSION=6.4
SYLIUS_MINOR := $(shell echo '$(SYLIUS_VERSION)' | cut -d. -f1,2)
SYLIUS_2_1 := $(filter 2.1,$(SYLIUS_MINOR))
SYMFONY_6_4 := $(filter 6.4,$(SYMFONY_VERSION))
EMPTY :=
SPACE := $(EMPTY) $(EMPTY)
COMMA := ,
API_PLATFORM_SF64_ADVISORIES := \
    PKSA-zv16-w3h2-shzm \
    PKSA-ynkn-ffpp-t7kj \
    PKSA-8n97-592t-zqn7 \
    PKSA-7vk1-5sxn-bn56 \
    PKSA-dnc8-62hq-gp6t \
    PKSA-5y1y-5nxq-5nds \
    PKSA-jqcy-c6jv-nz7g
LIBPHONENUMBER_ADVISORIES := PKSA-bwjr-ntkx-rszd
WEBSOCKET_ADVISORIES := PKSA-shms-m8yv-tf1f
AUDIT_IGNORE := $(strip $(if $(SYLIUS_2_1),sylius/sylius) $(if $(SYMFONY_6_4),$(API_PLATFORM_SF64_ADVISORIES)) $(LIBPHONENUMBER_ADVISORIES) $(WEBSOCKET_ADVISORIES))
AUDIT_IGNORE_JSON := [$(subst $(SPACE),$(COMMA),$(patsubst %,"%",$(AUDIT_IGNORE)))]
# TODO: Remove alpha when stable
SYLIUS_PACKAGES = sylius/test-application:"~$(SYLIUS_MINOR).0-alpha@alpha" sylius/sylius:"~$(SYLIUS_MINOR).0"
TEST_APPLICATION_WEBPACK_CAP := node -e 'const fs = require("fs"); const file = "vendor/sylius/test-application/package.json.dist"; const pkg = JSON.parse(fs.readFileSync(file, "utf8")); pkg.resolutions = { ...pkg.resolutions, webpack: ">=5.72 <5.109" }; fs.writeFileSync(file, JSON.stringify(pkg, null, 4) + "\n");'
PLUGIN_NAME=payplug/sylius-payplug-plugin

# Coverage runs inside Docker (PHP 8.2 + PCOV) instead of the host PHP, since the host's default
# `php`/`composer` may resolve to an unrelated version with no coverage driver installed. Assumes
# `vendor/` (and the Sylius test-application) is already installed on the host via `make install`.
IMAGE_DEV := sylius-payplug-plugin-dev
DOCKER_RUN := docker run --rm -v $(CURDIR):/app -w /app -u "$$(id -u):$$(id -g)" -e COMPOSER_HOME=/tmp/composer $(IMAGE_DEV)

PGSQL_CONTAINER := sylius-payplug-plugin-pgsql
PGSQL_READY_ATTEMPTS := 60
PGSQL_DATABASE_URL := postgresql://postgres:app@127.0.0.1:5433/test_application_test?serverVersion=16&charset=utf8
PGSQL_SCHEMA_COMMAND := doctrine:schema:update --force
PGSQL_VALIDATE_SCHEMA :=
PGSQL_TEST_COMMAND := phpunit:database

###
### DEVELOPMENT
### ¯¯¯¯¯¯¯¯¯¯¯
install: sylius ## Install all dependencies with [SYLIUS_VERSION=2.1.0] (latest patch of that minor) [SYMFONY_VERSION=6.4]
.PHONY: install

reset: ## Remove dependencies
	${CONSOLE} doctrine:database:drop --force --if-exists || true
	rm -rf vendor
.PHONY: reset

phpunit: ## Run PHPUnit tests
	./vendor/bin/phpunit
.PHONY: phpunit

database-test-mysql: ## Create and migrate the test database of [DATABASE_URL] (MySQL/MariaDB, default from the test application .env), then run the database tests on it
	export APP_ENV=test; \
	php -d memory_limit=-1 ${CONSOLE} doctrine:database:create --if-not-exists -n \
		&& php -d memory_limit=-1 ${CONSOLE} doctrine:migration:migrate -n \
		&& ${COMPOSER} phpunit:database
.PHONY: database-test-mysql

# The PostgreSQL schema is built from the Doctrine mapping with `doctrine:schema:update`: `doctrine:schema:create`
# fails on PostgreSQL by trying to create the existing `public` schema.
database-test-pgsql: ## Run the database tests on a throwaway PostgreSQL 16 container (port 5433)
	@# A container left by an interrupted run would make `docker run` fail on the name.
	@docker rm -f $(PGSQL_CONTAINER) >/dev/null 2>&1 || true
	docker run -d --rm --name $(PGSQL_CONTAINER) -e POSTGRES_PASSWORD=app -p 5433:5432 postgres:16 >/dev/null
	trap 'docker rm -f $(PGSQL_CONTAINER) >/dev/null' EXIT; \
	attempt=0; \
	until docker exec $(PGSQL_CONTAINER) pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1; do \
		attempt=$$((attempt + 1)); \
		if [ $$attempt -ge $(PGSQL_READY_ATTEMPTS) ]; then \
			echo "PostgreSQL was not ready after $(PGSQL_READY_ATTEMPTS) attempts." >&2; \
			docker logs $(PGSQL_CONTAINER); \
			exit 1; \
		fi; \
		sleep 1; \
	done; \
	export APP_ENV=test DATABASE_URL='$(PGSQL_DATABASE_URL)'; \
	php -d memory_limit=-1 ${CONSOLE} doctrine:database:create -n \
		&& php -d memory_limit=-1 ${CONSOLE} $(PGSQL_SCHEMA_COMMAND) -n \
		&& $(if $(PGSQL_VALIDATE_SCHEMA),php -d memory_limit=-1 ${CONSOLE} doctrine:schema:validate -n && )${COMPOSER} $(PGSQL_TEST_COMMAND)
.PHONY: database-test-pgsql

database-test-pgsql-full: ## Run the migrations and the full test suite on a throwaway PostgreSQL 16 container (port 5433) [PGSQL_VALIDATE_SCHEMA=1 also validates the schema]
	@$(MAKE) --no-print-directory database-test-pgsql \
		PGSQL_SCHEMA_COMMAND=doctrine:migration:migrate PGSQL_TEST_COMMAND=phpunit:all
.PHONY: database-test-pgsql-full

show-versions: ## Print the installed Sylius / Symfony / PHP versions
	@php -r 'echo "PHP ", PHP_VERSION, PHP_EOL;'
	@set -e; for p in sylius/sylius sylius/test-application symfony/framework-bundle; do ${COMPOSER} show $$p | grep -E '^(name|versions) +:'; done
.PHONY: show-versions

build-dev: ## Build the Docker image used to run coverage
	docker build -t $(IMAGE_DEV) .
.PHONY: build-dev

coverage: build-dev ## Run PHPUnit tests with a Clover coverage report (build/logs/clover.xml), via Docker
	$(DOCKER_RUN) composer test-coverage
.PHONY: coverage

###
### OTHER
### ¯¯¯¯¯¯
sylius: install-sylius
.PHONY: sylius

install-sylius: install-sylius-dependencies
	@# Sylius 2.1's admin and shop bundles require webpack ^5.72, and webpack 5.109+ breaks the @symfony/stimulus-bridge
	@# loader (Cannot find module 'webpack/lib/dependencies/LoaderDependency'). Sylius 2.2 caps it at >=5.72 <5.109 in
	@# the same files; the same cap is set here for 2.1 as a yarn resolution. It goes into package.json.dist because the
	@# test-application's preinstall script rebuilds package.json from it.
	$(if $(SYLIUS_2_1),$(TEST_APPLICATION_WEBPACK_CAP))
	${COMPOSER} test-application:install

install-sylius-dependencies: ## Install the Composer dependencies only, for [SYLIUS_VERSION] and [SYMFONY_VERSION]
	@echo "Installing Sylius ${SYLIUS_VERSION} using TestApplication"
	${COMPOSER} config extra.symfony.require "~${SYMFONY_VERSION}.0"
	@# Both packages are pinned to the minor of SYLIUS_VERSION (latest patch). sylius/sylius is pinned explicitly so the
	@# installed minor does not depend on what the test-application release requires.
	@# composer.lock is installed first when the running PHP satisfies it. Otherwise (a PHP newer than some locked
	@# packages allow) every package is resolved for the running PHP instead, which rewrites composer.lock: on a local
	@# checkout, `git checkout composer.json composer.lock` restores both files afterwards.
	@# Every sylius/sylius 2.1.x release is affected by advisories left unpatched upstream (Sylius 2.1 is out of security
	@# support, see the 2026-11-18 advisories on https://packagist.org/security-advisories/), and Composer 2.9+ refuses to
	@# resolve them. The ignore applies to the 2.1 minor only, so new advisories on 2.2 still block the install.
	@# API_PLATFORM_SF64_ADVISORIES are api-platform advisories whose fixed 4.4.x releases all require
	@# symfony/http-kernel ^7.4 || ^8.0, so no api-platform version is left installable on Symfony 6.4 (4.x ranges
	@# below; their 5.x ranges do not apply to Symfony 6.4):
	@# api-platform/state PKSA-zv16-w3h2-shzm (>=4.1.0,<4.4.9); api-platform/symfony PKSA-ynkn-ffpp-t7kj (>=4.1.0,<4.4.9)
	@# and PKSA-8n97-592t-zqn7 (<4.4.7); api-platform/serializer PKSA-7vk1-5sxn-bn56 and PKSA-dnc8-62hq-gp6t (<4.4.7),
	@# PKSA-5y1y-5nxq-5nds (>=4.0.0,<=4.4.8) and PKSA-jqcy-c6jv-nz7g (>=4.0.0,<4.4.11).
	@# They are ignored by ID for Symfony 6.4 only, so any other advisory still blocks the install.
	@# To be removed with the Symfony 6.4 matrix entries (PRE-3967).
	@# LIBPHONENUMBER_ADVISORIES: giggsey/libphonenumber-for-php PKSA-bwjr-ntkx-rszd (<=9.0.45, quadratic run time in
	@# findNumbers()) covers every 8.x release, and payplug/unified-plugin-core requires exactly 8.13.45, so no version is
	@# installable until UPC allows a fixed 9.x release. Neither the plugin nor UPC calls findNumbers(). It is ignored by ID
	@# for every Sylius and Symfony version, since any resolution without the lock hits it. To be removed once UPC allows a
	@# fixed libphonenumber version.
	@# WEBSOCKET_ADVISORIES: phrity/websocket PKSA-shms-m8yv-tf1f (a malformed handshake stops the Server) covers every 1.7
	@# release, and dmore/chrome-mink-driver 2.9.3 requires ^1.7. It is a Behat dependency only, used as a client. It is
	@# ignored by ID for every Sylius and Symfony version, like the previous one. To be removed once
	@# dmore/chrome-mink-driver is upgraded to a release that requires a fixed websocket version (2.11.4 requires ^3.7).
	@# These ignores are set for the resolution below only and removed right after, so composer.json keeps no trace of them.
	@# audit.ignore is used because Composer 2.9 does not know policy.advisories.ignore.
	$(if $(AUDIT_IGNORE),${COMPOSER} config --json audit.ignore '$(AUDIT_IGNORE_JSON)')
	if platform=$$(${COMPOSER} check-platform-reqs --lock 2>&1); then \
		${COMPOSER} install -n && ${COMPOSER} require --dev ${SYLIUS_PACKAGES} -n -W; \
	else \
		grep -v ' success *$$' <<< "$$platform"; \
		message="composer.lock does not fit PHP $$(php -r 'echo PHP_VERSION;'): resolving dependencies without the lock"; \
		if [ -n "$${GITHUB_ACTIONS:-}" ]; then echo "::warning::$$message"; else echo "$$message"; fi; \
		${COMPOSER} require --dev ${SYLIUS_PACKAGES} -n --no-update && ${COMPOSER} update -n; \
	fi; status=$$?; $(if $(AUDIT_IGNORE),${COMPOSER} config --unset audit;) exit $$status
	@$(MAKE) --no-print-directory show-versions
.PHONY: install-sylius-dependencies

behat-configure: ## Configure Behat
	(cd ${TEST_DIRECTORY} && cp behat.yml.dist behat.yml)
	(cd ${TEST_DIRECTORY} && sed -i "s#vendor/sylius/sylius/src/Sylius/Behat/Resources/config/suites.yml#vendor/${PLUGIN_NAME}/tests/Behat/Resources/suites.yml#g" behat.yml)
	(cd ${TEST_DIRECTORY} && sed -i "s#vendor/sylius/sylius/features#vendor/${PLUGIN_NAME}/features#g" behat.yml)
	(cd ${TEST_DIRECTORY} && sed -i '2i \ \ \ \ - { resource: "../vendor/${PLUGIN_NAME}/tests/Behat/Resources/services.xml\" }' config/services_test.yaml)
	(cd ${TEST_DIRECTORY} && sed -i '3i \ \ \ \ - { resource: "../vendor/${PLUGIN_NAME}/src/Resources/config/services.xml" }' config/services_test.yaml)
	(cd ${TEST_DIRECTORY} && sed -i '4i \ \ \ \ - { resource: "../vendor/sylius/refund-plugin/src/Resources/config/services.xml" }' config/services_test.yaml)
	(cd ${TEST_DIRECTORY} && sed -i '5i \ \ \ \ - { resource: "../vendor/sylius/refund-plugin/tests/Behat/Resources/services.xml" }' config/services_test.yaml)
	(cd ${TEST_DIRECTORY} && sed -i '6i \ \ \ \ - { resource: "services_payplug.yaml" }' config/services_test.yaml)

grumphp:
	vendor/bin/grumphp run

help: SHELL=/bin/bash
help: ## Display this help
	@IFS=$$'\n'; for line in `grep -h -E '^[a-zA-Z_#-]+:?.*?##.*$$' $(MAKEFILE_LIST)`; do if [ "$${line:0:2}" = "##" ]; then \
	echo $$line | awk 'BEGIN {FS = "## "}; {printf "\033[33m    %s\033[0m\n", $$2}'; else \
	echo $$line | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m%s\n", $$1, $$2}'; fi; \
	done; unset IFS;
.PHONY: help
