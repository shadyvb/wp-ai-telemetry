<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

/**
 * Registers the scripted {@see FakeTextModel} as a provider.
 *
 * The AI Client only binds an explicit model (`using_model()`) when its provider is registered.
 */
final class FakeProvider implements ProviderInterface {

	public static function register(): void {
		$registry = AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( FakeTextModel::PROVIDER_ID ) ) {
			$registry->registerProvider( self::class );
		}
	}

	public static function metadata(): ProviderMetadata {
		return FakeTextModel::text( '' )->providerMetadata();
	}

	public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
		$model = FakeTextModel::text( 'Hello from the fake model.' );
		if ( $modelConfig !== null ) {
			$model->setConfig( $modelConfig );
		}
		return $model;
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new class() implements ProviderAvailabilityInterface {
			public function isConfigured(): bool {
				return true;
			}
		};
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new class() implements ModelMetadataDirectoryInterface {
			public function listModelMetadata(): array {
				return [ FakeTextModel::text( '' )->metadata() ];
			}

			public function hasModelMetadata( string $modelId ): bool {
				return $modelId === FakeTextModel::MODEL_ID;
			}

			public function getModelMetadata( string $modelId ): ModelMetadata {
				return FakeTextModel::text( '' )->metadata();
			}
		};
	}
}
