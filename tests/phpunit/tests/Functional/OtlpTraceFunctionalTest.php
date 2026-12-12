<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Functional;

use WP_AI_Telemetry\Session;
use WP_AI_Telemetry\Tests\ObservationsFixtureNormalizer;
use WP_AI_Telemetry\Tests\ObservationsRestClient;
use WP_AI_Telemetry\Tests\Support\AgenticPromptRunner;
use WP_AI_Telemetry\Tests\TestEnv;
use WP_UnitTestCase;

/**
 * @group functional
 * @group otlp
 */
class OtlpTraceFunctionalTest extends WP_UnitTestCase {

	private ObservationsRestClient $observations_client;

	protected function setUp(): void {
		parent::setUp();
		$admins = get_users(
			[
				'role'   => 'administrator',
				'number' => 1,
			]
		);
		self::assertNotEmpty( $admins, 'Need an administrator user in the test database.' );
		wp_set_current_user( $admins[0]->ID );
		$this->observations_client = new ObservationsRestClient();
		Session::end();
	}

	protected function tearDown(): void {
		Session::end();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_s1_single_turn_matches_fixture(): void {
		$marker = wp_generate_uuid4();
		$prompt = AgenticPromptRunner::withTestMarker( 'Reply with exactly the word: pong', $marker );
		$result = AgenticPromptRunner::runSingleTurnText( $prompt );
		$this->assertGeneratesString( $result );
		$obs = $this->waitForObservationsByMarker( $marker );
		ObservationsFixtureNormalizer::assertFinalGenerationOutputExists( $obs );
		$this->assertMatchesFixture( 's1-single-turn.json', $obs );
	}

	public function test_s2_single_ability_matches_fixture(): void {
		$marker = wp_generate_uuid4();
		$prompt = AgenticPromptRunner::withTestMarker(
			'You must call the return_constant tool once (no arguments). Then reply using only the tool output, one word.',
			$marker
		);
		$result = AgenticPromptRunner::runWithAbilities(
			$prompt,
			null,
			[ 'wp-ai-telemetry-tests/return-constant' ]
		);
		$this->assertGeneratesString( $result );
		$obs = $this->waitForObservationsByMarker( $marker, 3 );
		ObservationsFixtureNormalizer::assertFinalGenerationOutputExists( $obs );
		$this->assertMatchesFixture( 's2-one-ability.json', $obs );
	}

	public function test_s3_two_abilities_matches_fixture(): void {
		$marker = wp_generate_uuid4();
		$prompt = AgenticPromptRunner::withTestMarker(
			'Use the add_numbers tool with a=3 and b=5 only. Reply with the single integer result, digits only.',
			$marker
		);
		$result = AgenticPromptRunner::runWithAbilities(
			$prompt,
			null,
			[
				'wp-ai-telemetry-tests/return-constant',
				'wp-ai-telemetry-tests/add-numbers',
			]
		);
		$this->assertGeneratesString( $result );
		$obs = $this->waitForObservationsByMarker( $marker, 3 );
		ObservationsFixtureNormalizer::assertFinalGenerationOutputExists( $obs );
		$this->assertMatchesFixture( 's3-two-abilities.json', $obs );
	}

	public function test_s4_session_two_single_turns_match_fixture(): void {
		$session_id = 'functional-s4-' . wp_generate_uuid4();
		Session::start( $session_id );
		$m1 = wp_generate_uuid4();
		$m2 = wp_generate_uuid4();
		$r1 = AgenticPromptRunner::runSingleTurnText(
			AgenticPromptRunner::withTestMarker( 'Reply with exactly: alpha', $m1 ),
			null
		);
		$this->assertGeneratesString( $r1 );
		$r2 = AgenticPromptRunner::runSingleTurnText(
			AgenticPromptRunner::withTestMarker( 'Reply with exactly: beta', $m2 ),
			null
		);
		$this->assertGeneratesString( $r2 );
		Session::end();
		// Two separate exports; the REST index may surface the first observation before the second.
		$obs = $this->waitForObservationsByConversation( $session_id, 2 );
		self::assertNotEmpty( $obs );
		ObservationsFixtureNormalizer::assertFinalGenerationOutputExists( $obs );
		$this->assertMatchesFixture( 's4-session-two-calls.json', $obs );
	}

	public function test_s5_session_agentic_matches_fixture(): void {
		$session_id = 'functional-s5-' . wp_generate_uuid4();
		Session::start( $session_id );
		$marker = wp_generate_uuid4();
		$result = AgenticPromptRunner::runWithAbilities(
			AgenticPromptRunner::withTestMarker(
				'Call return_constant once, then answer with that constant only.',
				$marker
			),
			null,
			[ 'wp-ai-telemetry-tests/return-constant' ]
		);
		$this->assertGeneratesString( $result );
		Session::end();
		// Tool-call generation, tool execution, final generation.
		$obs = $this->waitForObservationsByConversation( $session_id, 3 );
		self::assertNotEmpty( $obs );
		ObservationsFixtureNormalizer::assertFinalGenerationOutputExists( $obs );
		$this->assertMatchesFixture( 's5-session-agentic.json', $obs );
	}

	/**
	 * @param list<array<string, mixed>> $observations
	 */
	private function assertMatchesFixture( string $fixture_file, array $observations ): void {
		$set      = TestEnv::fixtureSet();
		$path     = dirname( __DIR__, 4 ) . '/tests/fixtures/observations/' . $set . '/' . $fixture_file;
		$actual   = ObservationsFixtureNormalizer::normalizeObservationsList( $observations );
		$expected = is_readable( $path ) ? rtrim( (string) file_get_contents( $path ), "\n" ) : null;
		if ( $expected !== $actual ) {
			// Print the actual normalized output so a mismatch can be inspected (and re-recorded) from CI logs.
			fwrite( STDERR, "\n[fixture-actual:{$set}/{$fixture_file}]\n" . $actual . "\n[/fixture-actual]\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		self::assertNotNull( $expected, "Missing fixture {$set}/{$fixture_file}: record it with composer record-functional-fixtures, or copy the [fixture-actual] block printed above." );
		self::assertTrue(
			$expected === $actual,
			'Normalized observations mismatch for ' . $set . '/' . $fixture_file
				. ' (expected bytes ' . strlen( (string) $expected ) . ', actual ' . strlen( $actual ) . ')'
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function waitForObservationsByMarker( string $marker, int $min_count = 1 ): array {
		$max = ObservationsRestClient::PUBLIC_API_POLL_MAX_ATTEMPTS;
		for ( $i = 0; $i < $max; $i++ ) {
			$trace_id = $this->observations_client->findTraceIdByMarker( $marker );
			if ( $trace_id !== null ) {
				$obs = $this->observations_client->fetchObservationsByTraceId( $trace_id );
				if ( count( $obs ) >= $min_count ) {
					return $obs;
				}
			}
			sleep( 2 );
		}
		self::fail(
			sprintf(
				'No exported trace with marker after %d poll attempts (Langfuse / public API).',
				$max
			)
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function waitForObservationsByConversation( string $conversation_id, int $min_count = 1 ): array {
		$max = ObservationsRestClient::PUBLIC_API_POLL_MAX_ATTEMPTS;
		for ( $i = 0; $i < $max; $i++ ) {
			$obs = $this->observations_client->collectObservationsByConversationId( $conversation_id );
			if ( count( $obs ) >= $min_count ) {
				return $obs;
			}
			sleep( 2 );
		}
		self::fail(
			sprintf(
				'Fewer than %d observations for conversation id after %d poll attempts (Langfuse / public API).',
				$min_count,
				$max
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $observations
	 */
	private function assertGeneratesString( mixed $value ): void {
		if ( $value instanceof \WP_Error ) {
			self::fail( $value->get_error_message() );
		}
		self::assertIsString( $value );
	}
}
