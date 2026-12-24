# Docker Development Environment

This guide explains how to set up a Docker development environment for working with the Monolog GDPR Filter library.

## Quick Start

### Using Docker Compose

```bash
# Clone the repository
git clone https://github.com/ivuorinen/monolog-gdpr-filter.git
cd monolog-gdpr-filter

# All commands in this guide use this compose file
export COMPOSE_FILE=docker/docker-compose.yml

# Start the development environment and install the dependencies
docker compose up -d
docker compose exec php composer install

# Run tests
docker compose exec php composer test
```

The image is defined in [docker/Dockerfile](../docker/Dockerfile) and the services in
[docker/docker-compose.yml](../docker/docker-compose.yml). It contains PCOV for code coverage, not Xdebug.

## Running Tests

### All Tests

```bash
docker compose exec php composer test
```

### With Coverage Report

```bash
docker compose exec php composer test:coverage
```

### Specific Test File

```bash
docker compose exec php ./vendor/bin/phpunit tests/GdprProcessorTest.php
```

### Specific Test Method

```bash
docker compose exec php ./vendor/bin/phpunit --filter testEmailMasking
```

## Running Linting Tools

### All Linting

`composer lint` also checks the Markdown files with `npx`. The image has no Node.js, so run it on the
host, or run the individual tools in the container.

### Individual Tools

```bash
# PHP CodeSniffer
docker compose exec php composer lint:tool:phpcs

# Auto-fix with PHPCBF
docker compose exec php composer lint:tool:phpcbf

# Psalm
docker compose exec php composer lint:tool:psalm

# PHPStan
docker compose exec php composer lint:tool:phpstan

# Rector (dry-run)
docker compose exec php ./vendor/bin/rector --dry-run
```

## Development Workflow

### Initial Setup

```bash
# Build containers
docker compose build

# Start services
docker compose up -d

# Install dependencies
docker compose exec php composer install

# Run initial checks
docker compose exec php composer lint:tool:psalm
docker compose exec php composer test
```

### Daily Development

```bash
# Start environment
docker compose up -d

# Make changes...

# Run tests
docker compose exec php composer test

# Run static analysis
docker compose exec php composer lint:tool:psalm
docker compose exec php composer lint:tool:phpstan
```

### Testing Multiple PHP Versions

```bash
# Test with PHP 8.5
docker compose --profile testing run php85 php -v
docker compose --profile testing run php85 ./vendor/bin/phpunit
```

## Debugging

### Interactive Shell

```bash
docker compose exec php sh
```

### View Logs

```bash
docker compose logs -f php
```

## Troubleshooting

### Permission Issues

If you encounter permission issues:

```bash
# Fix ownership
docker compose exec -u root php chown -R developer:developer /app

# Or run as root temporarily
docker compose exec -u root php composer install
```

### Composer Memory Limit

```bash
docker compose exec php php -d memory_limit=-1 /usr/bin/composer install
```

### Clear Caches

```bash
# Clear composer cache
docker compose exec php composer clear-cache

# Clear Psalm cache
docker compose exec php ./vendor/bin/psalm --clear-cache

# Clear PHPStan cache
docker compose exec php ./vendor/bin/phpstan clear-result-cache
```

## See Also

- [Symfony Integration](symfony-integration.md)
- [PSR-3 Decorator](psr3-decorator.md)
- [Framework Examples](framework-examples.md)
