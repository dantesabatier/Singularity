<?php

declare(strict_types=1);

namespace App\LLM;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Service\LLM\AnthropicClient;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\OllamaClient;
use Sabatier\Service\LLM\OpenAIClient;
use Sabatier\Service\LLM\StandardLLMClient;
use const App\LLMProvidersPreferencesKey;

/**
 * Configuration for an LLM service provider.
 *
 * Holds the endpoint URL, API key, and the list of models the provider exposes.
 * Acts as a factory for the appropriate `LLMClient` implementation via `client()`.
 * Providers are persisted in `UserDefaults` under `LLMProvidersPreferencesKey`; `all()` reads
 * that list and falls back to `defaults()` when nothing is stored.
 */
final class Provider
{
    /** @var Dictionary<mixed> The provider's serializable configuration. */
    public Dictionary $dictionaryRepresentation {
        get => new Dictionary([
            "name" => $this->name,
            "identifier" => $this->identifier,
            "url" => $this->url,
            "apiKey" => $this->apiKey,
            "models" => $this->models->map(fn(Model $model): Dictionary => $model->dictionaryRepresentation),
            "options" => $this->options,
        ]);
    }
    /** @var Dictionary<mixed> The provider configuration with the credential left out, which is what the preferences view renders into the page. This is tidiness rather than a boundary, and reading it as one would be a mistake. Singularity installs `PublicAccessPolicy`, so anyone who can load that page can already call the endpoints that use the key, and any agent reaching the MCP server can read and write the model at will — both deliberate, for an editor that runs on the machine of the person using it. Keeping the key out of an attribute in the markup protects no one from anything; it just keeps a credential out of a place that has no use for it. */
    public Dictionary $redactedDictionaryRepresentation {
        get => $this->dictionaryRepresentation->filter(fn(mixed $_, string $key): bool => $key !== "apiKey");
    }

    /**
     * @param string $name The provider's display name.
     * @param string $identifier The identifier selecting the client implementation.
     * @param URL $url The provider endpoint.
     * @param string $apiKey The provider credential.
     * @param ArrayClass<Model> $models The available models.
     * @param Dictionary<mixed> $options Extra generation fields merged into the body of every request (e.g. temperature, or Ollama's num_ctx/num_predict).
     */
    public function __construct(public readonly string $name, public readonly string $identifier, public readonly URL $url, public readonly string $apiKey, public readonly ArrayClass $models, public readonly Dictionary $options = new Dictionary())
    {
    }

    /**
     * Builds the client while preserving explicit provider options. An endpoint that ends in `/responses` speaks OpenAI's Responses API, the only one through which its reasoning models accept tools. With Anthropic, each turn reuses from the cache the conversation already sent; a `cache_control` among the options replaces the one set here.
     * @param string|null $model The selected model, or null for the client's default.
     */
    public function client(?string $model = null): LLMClient
    {
        $client = match ($this->identifier) {
            "anthropic" => new AnthropicClient($model, $this->url, $this->apiKey),
            "ollama" => new OllamaClient($model, $this->url, $this->apiKey),
            default => str_ends_with(rtrim($this->url->path, "/"), "/responses") ? new OpenAIClient($model, $this->url, $this->apiKey) : new StandardLLMClient($model, $this->url, $this->apiKey),
        };
        $client->extraBody = $this->options;
        if ($client instanceof AnthropicClient) {
            $client->cachePromptPrefix = true;
            $client->extraBody = new Dictionary(["cache_control" => ["type" => "ephemeral"]])->merging($this->options);
        }
        return $client;
    }

    /**
     * @return ArrayClass<Provider>
     */
    public static function all(): ArrayClass
    {
        if ($stored = UserDefaults::standard()->array(LLMProvidersPreferencesKey)) {
            $providers = $stored->map(fn(Dictionary $dictionary): Provider => ProviderBuilder::build($dictionary));
            if (!$providers->isEmpty) {
                return $providers;
            }
        }
        return self::defaults();
    }

    /**
     * Returns the configured provider with the identifier, or `null` when there is none.
     *
     * @param string $identifier The provider's identifier, as stored in preferences.
     */
    public static function find(string $identifier): ?self
    {
        return self::all()->first(fn(Provider $provider) => $provider->identifier === $identifier);
    }

    /**
     * The providers an installation offers before anyone edits the list.
     * @return ArrayClass<self>
     */
    public static function defaults(): ArrayClass
    {
        return new ArrayClass([self::anthropic(), self::openAI()]);
    }

    public static function anthropic(): self
    {
        return new self(
            name: "Anthropic",
            identifier: "anthropic",
            url: new URL("https://api.anthropic.com/v1/messages"),
            apiKey: "",
            models: new ArrayClass([new Model("Opus 5.6", "claude-opus-5-6"), new Model("Sonnet 5.6", "claude-sonnet-5-6"), new Model("Haiku 5.5", "claude-haiku-5-5")])
        );
    }

    /** The Responses endpoint, the only one through which OpenAI's reasoning models accept tools. */
    public static function openAI(): self
    {
        return new self(
            name: "OpenAI",
            identifier: "openai",
            url: new URL("https://api.openai.com/v1/responses"),
            apiKey: "",
            models: new ArrayClass([new Model("GPT-6.3 Astra", "gpt-6.3-astra"), new Model("GPT-6.2 Sol", "gpt-6.2-sol"), new Model("GPT-5.4-mini", "gpt-5.4-mini")])
        );
    }
}
