<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Unit;

use OpenTelemetry\API\Trace\SpanInterface;
use ReflectionMethod;
use WP_AI_Telemetry\Telemetry;
use WP_UnitTestCase;

/**
 * The log_prompts setting gates every message-content attribute.
 *
 * @covers \WP_AI_Telemetry\Telemetry
 */
class TelemetryContentLoggingTest extends WP_UnitTestCase {

	private function invoke( Telemetry $telemetry, string $method, mixed ...$args ): mixed {
		$ref = new ReflectionMethod( Telemetry::class, $method );
		$ref->setAccessible( true );
		return $ref->invoke( $telemetry, ...$args );
	}

	public function test_should_log_content_follows_setting(): void {
		self::assertTrue( $this->invoke( new Telemetry( [ 'log_prompts' => true ] ), 'should_log_content' ) );
		self::assertFalse( $this->invoke( new Telemetry( [ 'log_prompts' => false ] ), 'should_log_content' ) );
		self::assertFalse( $this->invoke( new Telemetry( [] ), 'should_log_content' ) );
	}

	public function test_output_messages_skipped_when_logging_off(): void {
		$span = $this->createMock( SpanInterface::class );
		$span->expects( self::never() )->method( 'setAttribute' );

		$this->invoke( new Telemetry( [ 'log_prompts' => false ] ), 'set_assistant_output_on_span', $span, 'secret answer' );
	}

	public function test_output_messages_set_when_logging_on(): void {
		$span = $this->createMock( SpanInterface::class );
		$span->expects( self::once() )
			->method( 'setAttribute' )
			->with( 'gen_ai.output.messages', self::stringContains( 'secret answer' ) )
			->willReturnSelf();

		$this->invoke( new Telemetry( [ 'log_prompts' => true ] ), 'set_assistant_output_on_span', $span, 'secret answer' );
	}
}
