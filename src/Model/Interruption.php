<?php

declare(strict_types=1);

namespace App\Model;

use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\LLM\LLMRunStopReason;

/**
 * @property LLMRunStopReason $stopReason
 * @property string|null $failureReason
 * @property Conversation|null $conversation
 */
final class Interruption extends ManagedObject
{
    /** Appends the failure's own words when there are any, because the stop reason alone cannot tell a bad key from an unknown model or a rate limit, nor what a rejected answer still had to correct. */
    public string $message {
        get {
            $message = match ($this->stopReason) {
                LLMRunStopReason::done => "The run ended without a complete answer.",
                LLMRunStopReason::iterationCap => "The iteration limit was reached.",
                LLMRunStopReason::deadline => "The run time limit was reached.",
                LLMRunStopReason::providerFailure => "The model provider could not complete the request.",
                LLMRunStopReason::toolProviderFailure => "The tool provider could not complete the request.",
                LLMRunStopReason::outputLimit => "The model reached its output limit.",
                LLMRunStopReason::refusal => "The model declined the request.",
                LLMRunStopReason::toolCallLimit => "The tool call limit was reached.",
                LLMRunStopReason::subagentCallLimit => "The subagent call limit was reached.",
                LLMRunStopReason::inputTokenLimit => "The input token budget was exhausted.",
                LLMRunStopReason::outputTokenLimit => "The output token budget was exhausted.",
                LLMRunStopReason::totalTokenLimit => "The total token budget was exhausted.",
                LLMRunStopReason::writeApprovalRequired => "A tool requires write approval; that call was not executed.",
                LLMRunStopReason::contextLimit => "The context exceeds the configured limit.",
                LLMRunStopReason::verificationFailed => "The answer did not pass its review.",
            };
            $failureReason = trim((string)$this->failureReason);
            return $failureReason === "" ? $message : "$message $failureReason";
        }
    }
    /** @var Dictionary<mixed> */
    public Dictionary $dictionaryRepresentation {
        get => new Dictionary(["stopReason" => $this->stopReason->value, "message" => $this->message]);
    }

    public function validateStopReason(LLMRunStopReason|string|null &$stopReason): bool
    {
        if (is_string($stopReason)) {
            $stopReason = LLMRunStopReason::from($stopReason);
        }
        return true;
    }
}
