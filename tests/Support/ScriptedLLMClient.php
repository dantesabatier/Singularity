<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use LogicException;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;

/** Answers each turn with the next one of a script, without reaching any provider. */
final class ScriptedLLMClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    /** @param ArrayClass<LLMTurn|Closure(): LLMTurn> $turns The turns in order; a closure runs when its turn comes. */
    public function __construct(private readonly ArrayClass $turns)
    {
        parent::__construct();
    }

    /**
     * Returns the arguments of a call as a provider's response decodes them, nested objects included.
     *
     * @param array<string, mixed> $arguments
     * @return Dictionary<mixed>
     */
    public static function arguments(array $arguments): Dictionary
    {
        /** @var stdClass $decoded */
        $decoded = json_decode((string)json_encode($arguments));
        return Dictionary::dictionaryWithArray($decoded, false);
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $turn = $this->turns->first ?? throw new LogicException("The script has no more turns.");
        $this->turns->removeFirst(1);
        return $turn instanceof Closure ? $turn() : $turn;
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     */
    #[Override]
    protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest
    {
        throw new LogicException("A scripted client does not build requests.");
    }

    /** @param Dictionary<mixed> $body */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        throw new LogicException("A scripted client does not parse responses.");
    }
}
