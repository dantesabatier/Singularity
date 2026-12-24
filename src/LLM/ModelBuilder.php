<?php

declare(strict_types=1);

namespace App\LLM;

use Sabatier\Foundation\Dictionary;

/** Reconstructs a Model from its dictionary representation (as produced by `Model::$dictionaryRepresentation`). */
final class ModelBuilder
{
    /**
     * Returns the model the dictionary describes, with an empty name or identifier where it has none.
     *
     * @param Dictionary<mixed> $dictionary The stored form of the model.
     */
    public static function build(Dictionary $dictionary): Model
    {
        return new Model($dictionary["name"] ?? "", $dictionary["identifier"] ?? "");
    }
}
