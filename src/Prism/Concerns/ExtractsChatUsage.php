<?php

namespace mindtwo\LaravelAiSpark\Prism\Concerns;

use Prism\Prism\ValueObjects\Usage;

trait ExtractsChatUsage
{
    /**
     * Extract token usage including vLLM prefix cache (`cached_tokens` / `created_cache_tokens`) and reasoning tokens.
     *
     * @param  array<string, mixed>  $data
     */
    protected function extractChatUsage(array $data): Usage
    {
        return new Usage(
            promptTokens: (int) data_get($data, 'usage.prompt_tokens', 0),
            completionTokens: (int) data_get($data, 'usage.completion_tokens', 0),
            cacheWriteInputTokens: (int) data_get($data, 'usage.prompt_tokens_details.created_cache_tokens', 0),
            cacheReadInputTokens: (int) data_get($data, 'usage.prompt_tokens_details.cached_tokens', 0),
            thoughtTokens: (int) data_get($data, 'usage.completion_tokens_details.reasoning_tokens', 0),
        );
    }

    /**
     * Extract chain-of-thought text from vLLM's `message.reasoning` or `message.reasoning_content` field.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractChatAdditionalContent(array $data): array
    {
        $reasoning = data_get($data, 'choices.0.message.reasoning')
            ?? data_get($data, 'choices.0.message.reasoning_content');

        if (is_string($reasoning) && $reasoning !== '') {
            return ['reasoning' => $reasoning];
        }

        return [];
    }
}
