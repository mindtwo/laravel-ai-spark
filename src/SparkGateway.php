<?php

namespace mindtwo\LaravelAiSpark;

use Generator;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\Prism\PrismException;
use Laravel\Ai\Gateway\Prism\PrismGateway;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Laravel\Ai\Responses\TextResponse;
use Prism\Prism\Embeddings\PendingRequest as EmbeddingsPendingRequest;
use Prism\Prism\Exceptions\PrismException as PrismVendorException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;

/**
 * Routes Laravel AI requests to the custom Prism provider registered under the driver name.
 *
 * The stock gateway maps drivers to a hard-coded list of Prism providers, so it cannot
 * resolve custom drivers.
 */
class SparkGateway extends PrismGateway
{
    /**
     * {@inheritdoc}
     */
    public function generateText(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
    ): TextResponse {
        if ($provider instanceof SparkProvider) {
            $timeout ??= $provider->defaultTimeout();
        }

        return parent::generateText(
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function streamText(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
    ): Generator {
        if ($provider instanceof SparkProvider) {
            $timeout ??= $provider->defaultTimeout();
        }

        return parent::streamText(
            $invocationId,
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
    ): EmbeddingsResponse {
        if (! $provider instanceof Provider) {
            throw new InvalidArgumentException('Embedding provider must extend ['.Provider::class.'].');
        }

        $providerOptions = [];

        if ($provider instanceof SparkProvider) {
            if ($provider->shouldSendEmbeddingsDimensions($dimensions)) {
                $providerOptions['dimensions'] = $dimensions;
            }

            if (($encodingFormat = $provider->embeddingsEncodingFormat()) !== null) {
                $providerOptions['encoding_format'] = $encodingFormat;
            }
        }

        $request = tap(
            Prism::embeddings(),
            fn ($prism) => $this->configure($prism, $provider, $model)
        )->withClientOptions([
            'timeout' => $timeout,
        ])->withProviderOptions($providerOptions);

        (new Collection($inputs))->each($request->fromInput(...));

        try {
            $response = $request->asEmbeddings();
        } catch (PrismVendorException $e) {
            throw PrismException::toAiException($e, $provider, $model);
        }

        return new EmbeddingsResponse(
            (new Collection($response->embeddings))->map->embedding->all(),
            (int) ($response->usage->tokens ?? 0),
            new Meta($provider->name(), $response->meta->model ?: $model),
        );
    }

    /**
     * @param  TextPendingRequest|StructuredPendingRequest|EmbeddingsPendingRequest  $prism
     */
    protected function configure($prism, Provider $provider, string $model): mixed
    {
        return $prism->using(
            $provider->driver(),
            $model,
            array_filter(
                [
                    ...$provider->additionalConfiguration(),
                    'api_key' => $provider->providerCredentials()['key'] ?? null,
                ],
                static fn (mixed $value): bool => $value !== null,
            ),
        );
    }
}
