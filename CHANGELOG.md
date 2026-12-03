# Changelog

All notable changes to `laravel-ai-spark` will be documented in this file.

## 2.0.0 - 2026-12-03

### Breaking changes

- Laravel AI SDK ^1.4 is required; SDK 0.3 is no longer supported.
- Read token counts from `usage->inputTokens` and `usage->outputTokens` instead of `promptTokens` and `completionTokens`.

### Changes

- Require Laravel AI SDK ^1.4 and replace the removed Prism gateway with the SDK’s native Chat Completions gateway.
- Preserve vLLM request defaults, attachment conversion, streaming usage, Cloudflare Access errors and base64 embeddings.
- Use the SDK’s `inputTokens` and `outputTokens` usage fields in tests and examples; preserve the server-reported embeddings model in response metadata.
- Fix automatic dimension forwarding, duplicate remote image downloads, empty downloads and nested FastAPI error parsing.
- Strip scripts and styles from proxy error previews and preserve HTTP-200 provider errors.
- Preserve mixed reasoning/text/usage SSE chunks and parse HTTP-date `Retry-After` values in Prism.
- Keep sampling/token provider defaults when the request does not override them and reject malformed embedding responses.
- Default bare test runs to the offline Unit suite; extend regressions and optional live coverage.
- Clarify SDK agent timeout behavior, optional cache telemetry and PDF support guidance.

## 1.2.0 - 2026-12-03

- Extract reported prefix cache (`cached_tokens` and optional `created_cache_tokens`) and reasoning token usage. Expose reasoning text through Prism additional content and stream events; Laravel AI 1.4 also exposes `$response->reasoning`.
- Support `delta.reasoning_content` (emitted by vLLM `--reasoning-parser`) in SSE streams and emit `'spark'` as the stream provider.
- Omit `"max_tokens": null` when an agent sets no token limit.
- Decode IEEE-754 float32 `encoding_format: "base64"` payloads on `/v1/embeddings` and support optional `dimensions` forwarding.
- Avoid undefined-key warnings when secondary connections omit `key`. Agent timeouts follow the SDK default (60 seconds), `#[Timeout]`, `timeout()` or an explicit argument; `SPARK_TIMEOUT` applies to server utilities.
- Parse plain-text and HTML reverse-proxy error responses (`401`, `403`, `502`–`504`) and forward `Retry-After` on `429`.
- Add `Spark::purge(?string $name = null)` to clear cached connections after config changes.
- Add optional `inline_remote_images` (`SPARK_INLINE_REMOTE_IMAGES`) to base64-inline `Image::fromUrl()` attachments on isolated networks.
- Add opt-in live LLM integration test suite (`composer test:live` / `tests/Integration/LiveSparkServerTest.php`) and `.env.example`.

## 1.1.1 - 2026-10-05

- Imagick is only reported as available when Ghostscript is installed; the probe no longer prints `gs: command not found`.

## 1.1.0 - 2026-10-05

- Document attachments are converted before the request, since vLLM rejects `file` content parts. Previously every document attachment failed with a 400.
- Text formats (`text/*`, JSON, XML, YAML, CSV) are inlined.
- PDF modes `text` (text layer via the optional `smalot/pdfparser`), `images` (page images via `pdftoppm` or Imagick) and `both`, per connection or per agent via the `attachments` provider option.
- Text, images and documents keep their order in the request; page images are labelled with file and page.
- `UnsupportedAttachmentException`, thrown before any request with reason and fix: missing parser or renderer, no text layer, encrypted or damaged PDF, too many pages, unsupported format, provider file IDs.
- `Spark` facade for server utilities: `health()`, `version()`, `models()`, `maxModelLength()`, `tokenize()`, `countTokens()`, `fits()`, `detokenize()`, `batch()`; `SparkServerException` on failures.
- `php artisan spark:status` to check a connection.

## 1.0.0 - 2026-10-05

- `spark` driver for the Laravel AI SDK: text, streaming, structured output and embeddings against vLLM's `/v1/chat/completions`.
- Custom headers per connection, e.g. Cloudflare Access service tokens, plus an optional Bearer key.
- Default request body options (`chat_template_kwargs`), overridable per agent.
- Omits `tools` / `tool_choice` when an agent has no tools and omits `structured_outputs`, both rejected by vLLM.
- Clear errors for Cloudflare Access redirects and 401/403 responses.
