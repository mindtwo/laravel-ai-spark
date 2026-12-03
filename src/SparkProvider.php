<?php

namespace mindtwo\LaravelAiSpark;

use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Providers\Concerns;
use Laravel\Ai\Providers\Provider;
use LogicException;

/**
 * Laravel AI provider for a self-hosted, OpenAI-compatible vLLM server such as an NVIDIA DGX Spark.
 */
class SparkProvider extends Provider implements EmbeddingProvider, TextProvider
{
    use Concerns\GeneratesEmbeddings;
    use Concerns\GeneratesText;
    use Concerns\HasEmbeddingGateway;
    use Concerns\HasTextGateway;
    use Concerns\StreamsText;

    public function __construct(SparkGateway $gateway, protected array $config, protected Dispatcher $events)
    {
        $this->textGateway = $gateway;
        $this->embeddingGateway = $gateway;
    }

    /**
     * Safely resolve the optional API key without triggering undefined index warnings when omitted.
     *
     * @return array{key: string|null}
     */
    public function providerCredentials(): array
    {
        return [
            'key' => isset($this->config['key']) ? (string) $this->config['key'] : null,
        ];
    }

    public function defaultTextModel(): string
    {
        return $this->configuredModel('text.default');
    }

    /**
     * vLLM usually serves a single model, so every tier falls back to the default.
     */
    public function cheapestTextModel(): string
    {
        return $this->config['models']['text']['cheapest'] ?? $this->defaultTextModel();
    }

    public function smartestTextModel(): string
    {
        return $this->config['models']['text']['smartest'] ?? $this->defaultTextModel();
    }

    public function defaultEmbeddingsModel(): string
    {
        return $this->configuredModel('embeddings.default');
    }

    public function defaultEmbeddingsDimensions(): int
    {
        return (int) ($this->config['models']['embeddings']['dimensions'] ?? 1024);
    }

    public function defaultTimeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 120));
    }

    public function shouldSendEmbeddingsDimensions(int $dimensions): bool
    {
        $configured = data_get($this->config, 'models.embeddings.send_dimensions');

        if ($configured !== null && $configured !== '' && $configured !== 'auto') {
            return filter_var($configured, FILTER_VALIDATE_BOOL);
        }

        return $dimensions !== $this->defaultEmbeddingsDimensions();
    }

    public function embeddingsEncodingFormat(): ?string
    {
        $format = data_get($this->config, 'models.embeddings.encoding_format');

        return is_string($format) && $format !== '' ? $format : null;
    }

    /**
     * vLLM answers an unknown model name with a 404, so fail early with a clearer message.
     */
    protected function configuredModel(string $key): string
    {
        $model = data_get($this->config, 'models.'.$key);

        if (blank($model)) {
            throw new LogicException(sprintf(
                'No model configured for AI provider [%s] at [models.%s]. Set SPARK_MODEL or pass a model explicitly.',
                $this->config['name'] ?? self::class,
                $key,
            ));
        }

        return (string) $model;
    }
}
