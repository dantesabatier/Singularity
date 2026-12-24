<?php

declare(strict_types=1);

namespace App\LLM;

use JsonSerializable;
use Override;
use Sabatier\Service\LLM\LLMRun;

/** Run status for the UI, separate from the history sent to the model. The notice of a run that stopped midway comes from the conversation's `Interruption`, which outlives the response. */
final readonly class RunStatus implements JsonSerializable
{
    private LLMRun $run;

    /** @param LLMRun $run The run whose status is reported. */
    public function __construct(LLMRun $run)
    {
        $this->run = $run;
    }

    /**
     * @return array{stopReason: string, isComplete: bool, isRetryable: ?bool}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            "stopReason" => $this->run->stopReason->value,
            "isComplete" => $this->run->isComplete,
            "isRetryable" => $this->run->isRetryable,
        ];
    }
}
