.PHONY: test lint verify preflight db-check migrate-status migrate

test:
	php tests/run.php

lint:
	find app public tests bin -type f -name '*.php' -print0 | xargs -0 -n1 php -l
	php -l bin/console

verify: lint test

preflight:
	php bin/console app:check

db-check:
	php bin/console db:check

migrate-status:
	php bin/console db:migrate:status

migrate:
	php bin/console db:migrate
