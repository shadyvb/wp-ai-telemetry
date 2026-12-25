<?php
/**
 * PHPUnit bootstrap for the integration suite.
 *
 * Runs the plugin against the real WP AI Client of the WordPress version under test (core on 7.0+,
 * the bundled standalone client on 6.x) with a scripted model and an in-memory span exporter, so it
 * needs no API keys and no OTLP backend. Used by the CI WordPress version matrix.
 *
 *   npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit-integration.xml.dist
 *
 * @package WP_AI_Telemetry\Tests
 */

define( 'WP_AI_TELEMETRY_TESTS_DIR', dirname( __DIR__ ) );
define( 'WP_AI_TELEMETRY_PLUGIN_DIR', dirname( __DIR__, 2 ) );

require_once WP_AI_TELEMETRY_PLUGIN_DIR . '/vendor/autoload.php';
require_once WP_AI_TELEMETRY_PLUGIN_DIR . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

// Only this plugin: provider plugins may require a newer WordPress than the one under test.
$GLOBALS['wp_tests_options'] = array_merge(
	(array) ( $GLOBALS['wp_tests_options'] ?? [] ),
	[
		'active_plugins'           => [ 'wp-ai-telemetry/plugin.php' ],
		'wp_ai_telemetry_settings' => [
			'enabled'       => true,
			// Never contacted: spans go to the in-memory exporter installed below.
			'otlp_endpoint' => 'http://127.0.0.1:4318',
			'log_prompts'   => true,
			'sampling_rate' => 1.0,
		],
	]
);

if ( false !== getenv( 'WP_TESTS_DIR' ) ) {
	$wp_tests_dir = getenv( 'WP_TESTS_DIR' );
} elseif ( false !== getenv( 'WP_DEVELOP_DIR' ) ) {
	$wp_tests_dir = getenv( 'WP_DEVELOP_DIR' ) . '/tests/phpunit';
} else {
	$wp_tests_dir = '/tmp/wordpress-tests-lib';
}

require $wp_tests_dir . '/includes/bootstrap.php';

\WP_AI_Telemetry\Tests\Support\SpanCapture::install();
