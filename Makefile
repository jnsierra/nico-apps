# Atajos para el entorno local (todo corre dentro de Docker con Laravel Sail).
SAIL := ./vendor/bin/sail
DOCKER_COMPOSER := docker run --rm -v "$(CURDIR)":/app -w /app composer:2
# Sin vendor/ todavía no existe Sail: se instala con la imagen de Composer, que no trae la extensión intl
# que pide Filament. Los scripts (package:discover, filament:upgrade) corren después, ya dentro de Sail.
BOOTSTRAP_FLAGS := --no-scripts --ignore-platform-req=ext-intl

.PHONY: install up down restart test migrate fresh seed shell logs artisan composer

## Primera vez: lo mismo que "up" (instala dependencias, crea .env y su clave, y migra)
install: up

## Levanta app + MariaDB + Mailpit y aplica migraciones pendientes. La primera vez instala todo
up:
	@test -d vendor || { $(DOCKER_COMPOSER) composer install $(BOOTSTRAP_FLAGS) && touch vendor/.pending-scripts; }
	@test -f .env || (cp .env.example .env && echo "Creado .env desde .env.example")
	$(SAIL) up -d --wait
	@grep -q '^APP_KEY=$$' .env && $(SAIL) artisan key:generate || true
	@test ! -f vendor/.pending-scripts || { $(SAIL) composer run-script post-autoload-dump && rm vendor/.pending-scripts; }
	$(SAIL) artisan migrate --force
	@echo "Listo: http://localhost:8090  ·  Mailpit: http://localhost:8026"

down:
	$(SAIL) down

restart: down up

test:
	$(SAIL) test

migrate:
	$(SAIL) artisan migrate

## Borra la base de desarrollo y la vuelve a crear vacía
fresh:
	$(SAIL) artisan migrate:fresh

## Carga el viaje de ejemplo (Paipa 2026). Solo para local
seed:
	$(SAIL) artisan db:seed

shell:
	$(SAIL) shell

logs:
	$(SAIL) logs -f

## Uso: make artisan c="route:list"
artisan:
	$(SAIL) artisan $(c)

## Uso: make composer c="require paquete/x"
composer:
	$(SAIL) composer $(c)
