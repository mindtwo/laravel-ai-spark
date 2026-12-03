<?php

namespace mindtwo\LaravelAiSpark\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use mindtwo\LaravelAiSpark\Prism\Concerns\BuildsRequestOptions;
use mindtwo\LaravelAiSpark\Prism\Maps\MessageMap;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\OpenRouter\Handlers\Stream as OpenRouterStream;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream extends OpenRouterStream
{
    use BuildsRequestOptions;

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $response = $this->sendRequest($request);

        foreach ($this->processStream($response, $request) as $event) {
            if ($event instanceof StreamStartEvent) {
                yield new StreamStartEvent(
                    id: $event->id,
                    timestamp: $event->timestamp,
                    model: $event->model,
                    provider: 'spark',
                    metadata: $event->metadata,
                );

                continue;
            }

            yield $event;
        }
    }

    protected function sendRequest(Request $request): Response
    {
        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post(
                'chat/completions',
                array_merge([
                    'stream' => true,
                    'model' => $request->model(),
                    'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                ], $this->buildRequestOptions($request, [
                    'stream_options' => ['include_usage' => true],
                ]))
            );

        return $response;
    }

    /**
     * Support both `delta.reasoning` (modern vLLM / OpenAI style) and `delta.reasoning_content` (vLLM `--reasoning-parser`).
     *
     * @param  array<string, mixed>  $data
     */
    protected function hasReasoningDelta(array $data): bool
    {
        return isset($data['choices'][0]['delta']['reasoning'])
            || isset($data['choices'][0]['delta']['reasoning_content']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractReasoningDelta(array $data): string
    {
        return (string) (data_get($data, 'choices.0.delta.reasoning')
            ?? data_get($data, 'choices.0.delta.reasoning_content')
            ?? '');
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $line = trim(substr($line, strlen('data:')));

        if ($line === '' || Str::contains($line, '[DONE]')) {
            return null;
        }

        try {
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new PrismStreamDecodeException('Spark', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractUsage(array $data): ?Usage
    {
        $usage = data_get($data, 'usage');

        if (! is_array($usage)) {
            return null;
        }

        return new Usage(
            promptTokens: (int) data_get($usage, 'prompt_tokens', 0),
            completionTokens: (int) data_get($usage, 'completion_tokens', 0),
            cacheWriteInputTokens: (int) data_get($usage, 'prompt_tokens_details.created_cache_tokens', 0),
            cacheReadInputTokens: (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0),
            thoughtTokens: (int) data_get($usage, 'completion_tokens_details.reasoning_tokens', 0),
        );
    }
}
