<?php

namespace mindtwo\LaravelAiSpark\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use mindtwo\LaravelAiSpark\Prism\Concerns\BuildsRequestOptions;
use mindtwo\LaravelAiSpark\Prism\Concerns\ExtractsChatUsage;
use mindtwo\LaravelAiSpark\Prism\Concerns\ValidatesChatResponse;
use mindtwo\LaravelAiSpark\Prism\Maps\MessageMap;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\OpenRouter\Handlers\Stream as OpenRouterStream;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class Stream extends OpenRouterStream
{
    use BuildsRequestOptions;
    use ExtractsChatUsage;
    use ValidatesChatResponse;

    /** @return Generator<StreamEvent> */
    public function handle(Request $request): Generator
    {
        // Nested tool turns and completion generators may reuse their integer keys.
        foreach ($this->processStream($this->sendRequest($request), $request) as $event) {
            yield $event;
        }
    }

    /**
     * Process every field of a chunk before advancing; reasoning may share a chunk with text or usage.
     *
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0): Generator
    {
        if ($depth === 0) {
            $this->state->reset();
        }

        $text = '';
        $toolCalls = [];

        while (! $response->getBody()->eof()) {
            $data = $this->parseNextDataLine($response->getBody());

            if ($data === null) {
                continue;
            }

            $this->validateResponse($data);

            if ($this->state->shouldEmitStreamStart()) {
                $this->state->withMessageId(EventID::generate('msg'))->markStreamStarted();
                yield new StreamStartEvent(EventID::generate(), time(), $data['model'] ?? $request->model(), 'spark');
            }

            if ($this->state->shouldEmitStepStart()) {
                $this->state->markStepStarted();
                yield new StepStartEvent(EventID::generate(), time());
            }

            if (($usage = $this->extractUsage($data)) !== null) {
                $this->state->addUsage($usage);
            }

            $reasoning = $this->extractReasoningDelta($data);

            if ($reasoning !== '') {
                if ($this->state->shouldEmitThinkingStart()) {
                    $this->state->withReasoningId(EventID::generate('reasoning'))->markThinkingStarted();
                    yield new ThinkingStartEvent(EventID::generate(), time(), $this->state->reasoningId());
                }

                $this->state->appendThinking($reasoning);
                yield new ThinkingEvent(EventID::generate(), time(), $reasoning, $this->state->reasoningId());
            }

            $content = $this->extractContentDelta($data);

            if ($content !== '' || $this->hasToolCalls($data)) {
                yield from $this->completeThinking();
            }

            if ($content !== '') {
                if ($this->state->shouldEmitTextStart()) {
                    $this->state->markTextStarted();
                    yield new TextStartEvent(EventID::generate(), time(), $this->state->messageId());
                }

                $text .= $content;
                yield new TextDeltaEvent(EventID::generate(), time(), $content, $this->state->messageId());
            }

            if ($this->hasToolCalls($data)) {
                $toolCalls = $this->extractToolCalls($data, $toolCalls);
            }

            if (data_get($data, 'choices.0.finish_reason') !== null) {
                yield from $this->completeThinking();
                yield from $this->completeText();
                $this->state->withFinishReason($this->mapFinishReason($data));

                if ($this->mapFinishReason($data) === FinishReason::ToolCalls) {
                    yield from $this->handleToolCalls($request, $text, $toolCalls, $depth);

                    return;
                }
            }
        }

        yield from $this->completeThinking();
        yield from $this->completeText();
        $this->state->markStepFinished();
        yield new StepFinishEvent(EventID::generate(), time());
        yield $this->emitStreamEndEvent();
    }

    /** @return Generator<StreamEvent> */
    protected function completeThinking(): Generator
    {
        if ($this->state->hasThinkingStarted()) {
            $this->state->markThinkingCompleted();
            yield new ThinkingCompleteEvent(EventID::generate(), time(), $this->state->reasoningId());
        }
    }

    /** @return Generator<StreamEvent> */
    protected function completeText(): Generator
    {
        if ($this->state->hasTextStarted()) {
            $this->state->markTextCompleted();
            yield new TextCompleteEvent(EventID::generate(), time(), $this->state->messageId());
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
        return is_array($data['usage'] ?? null) ? $this->extractChatUsage($data) : null;
    }
}
