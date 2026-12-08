.PHONY: install update serve fresh audit analyse test build autofix checkup bump version docker-check

# Version bumping -------------------------------------------------------------
# Accept a bare argument after `bump` / `checkup`, e.g. `make bump minor`.
# Equivalent long form: `make bump VERSION=minor`.
ifneq ($(filter bump checkup,$(firstword $(MAKECMDGOALS))),)
  BUMP_ARG := $(word 2,$(MAKECMDGOALS))
  ifneq ($(BUMP_ARG),)
    VERSION := $(BUMP_ARG)
    # Swallow the argument so make doesn't treat it as a target of its own.
    $(eval $(BUMP_ARG):;@:)
  endif
endif
VERSION ?= patch

install:
	@echo "🔧 Installing dependencies..."
	composer install
	npm install

update:
	@echo "🔧 Updating dependencies..."
	composer update
	npm update

serve:
	@echo "🚀 Starting Laravel and Vite ($(MODE))..."
ifeq ($(MODE),background)
	nohup php artisan serve > storage/logs/artisan-serve.log 2>&1 &
	nohup npm run dev > storage/logs/vite-dev.log 2>&1 &
else
	php artisan serve & npm run dev
endif

fresh:
	@echo "🗑️  Resetting database..."
	php artisan migrate:fresh --seed

audit:
	@echo "🔒 Audit..."
	composer audit --no-dev
	npm audit

analyse:
	@echo "🧪 Analyse code..."
	php artisan optimize
	php artisan config:clear
	php artisan route:clear
	php artisan event:clear
	php artisan view:clear
	vendor/bin/pint --test
	php -d memory_limit=-1 vendor/bin/phpstan analyse
	npm run lint

autofix:
	@echo "🤖 Auto fix code..."
	vendor/bin/pint

test:
	@echo "🧪 Running tests..."
	vendor/bin/phpunit --testdox
	@echo "🗑️  Resetting the local database to the seed data for Cypress..."
	php artisan migrate:fresh --seed
	npx cypress run

docker-check:
	@if ! command -v docker > /dev/null; then \
		echo "⚠️  Docker not available, skipping the image check (CI still runs it)"; exit 0; \
	fi; \
	echo "🐳 Building and starting the Docker image..."; \
	docker build -t happynotes:check . || exit 1; \
	docker run -d --rm --name happynotes-check -p 8089:80 happynotes:check || exit 1; \
	for i in $$(seq 1 30); do \
		if curl -fs http://127.0.0.1:8089/up > /dev/null && curl -fs http://127.0.0.1:8089/login > /dev/null; then \
			echo "✅ Docker image works"; docker stop happynotes-check > /dev/null; exit 0; \
		fi; \
		sleep 2; \
	done; \
	docker logs happynotes-check; docker stop happynotes-check > /dev/null; echo "❌ Docker image does not respond"; exit 1

build:
	@echo "📦 Building frontend..."
	npm run build

version:
	@grep -o '"version": *"[^"]*"' composer.json | head -1 | sed 's/.*"\([^"]*\)"$$/\1/'

bump:
	@current=$$($(MAKE) --no-print-directory version); \
	major=$${current%%.*}; rest=$${current#*.}; minor=$${rest%%.*}; patch=$${rest##*.}; \
	case "$(VERSION)" in \
		major) new="$$((major + 1)).0.0" ;; \
		minor) new="$$major.$$((minor + 1)).0" ;; \
		patch|micro) new="$$major.$$minor.$$((patch + 1))" ;; \
		[0-9]*.[0-9]*.[0-9]*) new="$(VERSION)" ;; \
		*) echo "❌ Unknown version '$(VERSION)'. Use major, minor, patch, micro or X.Y.Z."; exit 1 ;; \
	esac; \
	if [ "$$new" = "$$current" ]; then \
		echo "ℹ️  Version already $$current, nothing to do."; \
	else \
		sed -i.bak "s/\"version\": \"$$current\"/\"version\": \"$$new\"/" composer.json && rm composer.json.bak; \
		echo "🔒 Refreshing composer.lock hash..."; \
		composer update --lock --no-scripts --no-interaction; \
		echo "📦 Version bumped: $$current → $$new"; \
	fi

checkup:
	@echo "🧰 Full project checkup: update → serve (bg) → audit → analyse → test → docker"
	$(MAKE) update
	$(MAKE) fresh
	$(MAKE) serve MODE=background
	sleep 5
	$(MAKE) audit
	$(MAKE) analyse
	$(MAKE) test
	$(MAKE) docker-check
	@echo ""
	@echo "✅ All checks passed! Preparing commit..."
	@$(MAKE) --no-print-directory bump VERSION=$(VERSION)
	@new_version=$$($(MAKE) --no-print-directory version); \
	message="Update dependencies + bump version to $$new_version"; \
	git add composer.json composer.lock package-lock.json; \
	echo ""; \
	echo "📋 Staged changes:"; \
	git diff --cached --stat; \
	echo ""; \
	if command -v pbcopy > /dev/null; then \
		echo "$$message" | pbcopy; \
		echo "✅ Ready! Open GitHub Desktop, paste (Cmd+V) commit message, and commit."; \
	else \
		echo "✅ Ready! Commit message: $$message"; \
	fi
