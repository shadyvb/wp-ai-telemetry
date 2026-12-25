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

	public static function model( string $model_id, ?ModelConfig $model_config = null ): ModelInterface {
		$model = FakeTextModel::text( 'Hello from the fake model.' );
		if ( $model_config !== null ) {
			$model->setConfig( $model_config );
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

			public function hasModelMetadata( string $model_id ): bool {
				return $model_id === FakeTextModel::MODEL_ID;
			}

			public function getModelMetadata( string $model_id ): ModelMetadata {
				if ( ! $this->hasModelMetadata( $model_id ) ) {
					throw new \InvalidArgumentException( 'Unknown fake model: ' . $model_id );
				}
				return FakeTextModel::text( '' )->metadata();
			}
		};
	}
}
