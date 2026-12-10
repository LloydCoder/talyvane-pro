.PHONY: test lint verify

test:
	php tests/run.php

lint:
	find app public tests -type f -name '*.php' -print0 | xargs -0 -n1 php -l

verify: lint test
