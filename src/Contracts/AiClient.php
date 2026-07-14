<?php

namespace Hassanjrao\AiLogSearch\Contracts;

/**
 * A minimal AI client: given an instruction, return a JSON object matching the
 * filter shape used by LogQueryInterpreter. Bind your own implementation to
 * this interface to use a provider the package doesn't ship a driver for.
 */
interface AiClient
{
    /**
     * Send the instruction and return the decoded JSON object, or null when
     * the provider gave no usable answer.
     *
     * @param  string $instruction
     * @return array|null
     */
    public function completeJson(string $instruction): ?array;
}
