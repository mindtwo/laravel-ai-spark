<?php

namespace mindtwo\LaravelAiSpark\Prism\Handlers;

use Illuminate\Http\Client\Response;
use mindtwo\LaravelAiSpark\Prism\Concerns\BuildsRequestOptions;
use mindtwo\LaravelAiSpark\Prism\Concerns\ExtractsChatUsage;
use mindtwo\LaravelAiSpark\Prism\Concerns\ValidatesChatResponse;
use mindtwo\LaravelAiSpark\Prism\Maps\MessageMap;
use Prism\Prism\Providers\OpenRouter\Handlers\Structured as OpenRouterStructured;
use Prism\Prism\Providers\OpenRouter\Maps\ToolCallMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Step;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Structured output via the standard OpenAI `response_format` field.
 *
 * The OpenRouter handler also sends `structured_outputs: true`, which vLLM rejects
 * because it reserves that key for its own structured outputs parameter object.
 */
class Structured extends OpenRouterStructured
{
    use BuildsRequestOptions;
    use ExtractsChatUsage;
    use ValidatesChatResponse;

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        $defaultResponseFormat = [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $request->schema()->name(),
                'strict' => $request->providerOptions('schema.strict') ?? true,
                'schema' => $request->schema()->toArray(),
            ],
        ];

        $options = $this->buildRequestOptions($request);
        unset($options['schema']);
        $options['response_format'] ??= $defaultResponseFormat;

        /** @var Response $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            ], $options)
        );

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, ToolResult>  $toolResults
     */
    protected function addStep(array $data, Request $request, array $toolResults = []): void
    {
        $this->responseBuilder->addStep(new Step(
            text: data_get($data, 'choices.0.message.content') ?? '',
            finishReason: $this->mapFinishReason($data),
            usage: $this->extractChatUsage($data),
            meta: new Meta(
                id: (string) data_get($data, 'id', ''),
                model: (string) data_get($data, 'model', $request->model()),
            ),
            messages: $request->messages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: $this->extractChatAdditionalContent($data),
            toolCalls: ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])),
            providerToolCalls: [],
            toolResults: $toolResults,
            raw: $data,
        ));
    }
}
