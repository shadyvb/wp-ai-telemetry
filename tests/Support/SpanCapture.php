<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * Swaps the global OpenTelemetry tracer provider for one that keeps finished spans in memory.
 *
 * The plugin still registers its own OTLP provider on `plugins_loaded`; installing this one
 * afterwards makes `Globals::tracerProvider()` return it, so tests can assert on spans without
 * an OTLP backend.
 */
final class SpanCapture {

	private static ?InMemoryExporter $exporter = null;

	public static function install(): void {
		if ( self::$exporter !== null ) {
			return;
		}
		self::$exporter = new InMemoryExporter();
		$provider       = new TracerProvider( new SimpleSpanProcessor( self::$exporter ) );
		// The scope is intentionally never detached: the capture provider stays global for the whole run.
		Sdk::builder()->setTracerProvider( $provider )->buildAndRegisterGlobal();
	}

	public static function reset(): void {
		self::$exporter?->getStorage()->exchangeArray( [] );
	}

	/**
	 * @return list<SpanDataInterface>
	 */
	public static function spans(): array {
		if ( self::$exporter === null ) {
			return [];
		}
		return array_values( self::$exporter->getSpans() );
	}
}
