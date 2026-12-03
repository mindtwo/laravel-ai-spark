<?php

namespace mindtwo\LaravelAiSpark;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Gateway\OpenAiCompatible\OpenAiCompatibleGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use mindtwo\LaravelAiSpark\Attachments\AttachmentOptions;
use mindtwo\LaravelAiSpark\Attachments\LaravelMessageMapper;

/**
 * Adds vLLM options and attachment conversion to Laravel AI's Chat Completions gateway.
 */
class SparkGateway extends OpenAiCompatibleGateway
{
    protected AttachmentOptions $attachmentOptions;

    public function __construct(Dispatcher $events, protected LaravelMessageMapper $messages)
    {
        parent::__construct($events);

        $this->attachmentOptions = new AttachmentOptions;
    }

    protected function buildStepBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        $config = $provider->additionalConfiguration();
        $providerOptions = $options?->providerOptions($provider->name()) ?? [];
        $overrides = $providerOptions['attachments'] ?? [];
        $this->attachmentOptions = AttachmentOptions::fromArray($config['attachments'] ?? [])->merge(
            is_array($overrides) ? $overrides : ['pdf' => $overrides],
        );

        $body = array_replace_recursive(
            $config['options'] ?? [],
            parent::buildStepBody($provider, $model, $instructions, $messages, $tools, $schema, $options, $stepContext),
        );

        unset($body['attachments']);

        return $body;
    }

    protected function mapUserMessage(UserMessage|Message $message, array &$chatMessages): void
    {
        if (! $message instanceof UserMessage || $message->attachments->isEmpty()) {
            parent::mapUserMessage($message, $chatMessages);

            return;
        }

        $chatMessages[] = $this->messages->map($message, $this->attachmentOptions);
    }

    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        $config = $provider->additionalConfiguration();
        $key = $provider->providerCredentials()['key'] ?? null;
        $timeout ??= $provider instanceof SparkProvider ? $provider->defaultTimeout() : 120;

        return Http::baseUrl($this->baseUrl($provider))
            ->withHeaders(array_filter($config['headers'] ?? [], filled(...)))
            ->when(filled($key), fn (PendingRequest $client) => $client->withToken($key))
            ->timeout($timeout)
            ->withoutRedirecting()
            ->afterResponse(function (Response $response): Response {
                if ($response->redirect()) {
                    throw new AiException(sprintf(
                        'Spark redirected the request (%d to %s). Cloudflare Access most likely rejected the service token.',
                        $response->status(),
                        $response->header('Location') ?: 'unknown location',
                    ));
                }

                return $response;
            })
            ->throw();
    }

    /**
     * Preserve readable proxy errors while the SDK handles retry and failover errors.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function withErrorHandling(string $providerName, Closure $callback): mixed
    {
        return parent::withErrorHandling($providerName, function () use ($callback) {
            try {
                return $callback();
            } catch (RequestException $e) {
                $status = $e->response->status();

                if ($status === 429 || in_array($status, $this->overloadedStatusCodes(), true)) {
                    throw $e;
                }

                $data = $e->response->json();
                $message = is_array($data)
                    ? (data_get($data, 'error.message') ?? data_get($data, 'message') ?? data_get($data, 'detail'))
                    : null;

                if (is_array($message)) {
                    $message = implode(', ', array_map('strval', $message));
                }

                if (! is_string($message) || trim($message) === '') {
                    $message = trim((string) preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', ' ', $e->response->body()) ?? ''));
                    $message = mb_strimwidth($message, 0, 240, '...') ?: $e->response->reason();
                }

                throw new AiException(sprintf(
                    'Spark rejected the request (%d): %s%s',
                    $status,
                    $message,
                    $status === 403 ? '. Check the Cloudflare Access service token and allowed network.' : '',
                ), $status, $e);
            }
        });
    }

    protected function streamOptions(Provider $provider): ?array
    {
        return $provider->additionalConfiguration()['stream_options'] ?? ['include_usage' => true];
    }

    protected function extractUsage(array $data): TextUsage
    {
        $usage = $data['usage'] ?? [];

        return new TextUsage(
            inputTokens: $usage['prompt_tokens'] ?? 0,
            outputTokens: $usage['completion_tokens'] ?? 0,
            cacheReadInputTokens: $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            cacheWriteInputTokens: $usage['prompt_tokens_details']['created_cache_tokens'] ?? null,
            reasoningTokens: $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
        );
    }

    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
        array $providerOptions = [],
    ): EmbeddingsResponse {
        if (! $provider instanceof SparkProvider) {
            throw new InvalidArgumentException('Embedding provider must extend ['.SparkProvider::class.'].');
        }

        $body = ['model' => $model, 'input' => $inputs];

        if ($provider->shouldSendEmbeddingsDimensions($dimensions)) {
            $body['dimensions'] = $dimensions;
        }

        if (($encodingFormat = $provider->embeddingsEncodingFormat()) !== null) {
            $body['encoding_format'] = $encodingFormat;
        }

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)->post('embeddings', array_merge($body, $providerOptions)),
        );
        $data = $response->json() ?? [];
        $this->validateTextResponse($data);

        return (new EmbeddingsResponse(
            $this->parseEmbeddings($data, count($inputs)),
            new Usage((int) ($data['usage']['prompt_tokens'] ?? $data['usage']['total_tokens'] ?? 0)),
            new Meta($provider->name(), $data['model'] ?? $model),
        ))->withRawResponse($response);
    }

    protected function parseEmbeddings(array $data, int $expectedCount): array
    {
        foreach ($data['data'] ?? [] as $index => $item) {
            if (! is_string($item['embedding'] ?? null)) {
                continue;
            }

            $binary = base64_decode($item['embedding'], true);

            if ($binary === false || $binary === '' || strlen($binary) % 4 !== 0) {
                throw new AiException('Spark Error: Invalid base64 embedding payload');
            }

            $data['data'][$index]['embedding'] = array_values(unpack('g*', $binary) ?: []);
        }

        return parent::parseEmbeddings($data, $expectedCount);
    }
}
