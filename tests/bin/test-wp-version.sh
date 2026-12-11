#!/usr/bin/env bash
# Runs the integration and unit suites against one WordPress version, the way CI does.
#
#   tests/bin/test-wp-version.sh 7.2
#   tests/bin/test-wp-version.sh 6.9.12
#   tests/bin/test-wp-version.sh trunk
#
# Writes .wp-env.override.json (git-ignored) and restarts wp-env. Delete that file to go back
# to the default environment. On WordPress 7.0+ the bundled standalone AI Client is
# removed from vendor/ (as in the release zip); run `composer install` to restore it.
set -euo pipefail

version="${1:?Usage: $0 <wordpress-version|trunk>}"
cd "$(dirname "$0")/../.."

if [ "$version" = "trunk" ]; then
	core="WordPress/WordPress#master"
else
	core="https://downloads.wordpress.org/release/wordpress-${version}.zip"
fi

composer install --no-interaction --no-progress
major="${version%%.*}"
if [ "$version" = "trunk" ] || [ "$major" -ge 7 ]; then
	composer remove --dev wordpress/wp-ai-client --no-interaction --no-progress
	git checkout -- composer.json composer.lock
fi

printf '{\n\t"core": "%s",\n\t"plugins": [ "." ]\n}\n' "$core" > .wp-env.override.json

npx wp-env start --update
npx wp-env run tests-cli wp core version --extra
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit-integration.xml.dist
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit.xml.dist --testsuite=unit
