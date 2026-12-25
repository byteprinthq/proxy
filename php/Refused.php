<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A request that cannot be done, with a reason the page has words for in every language. */
final class Refused extends RuntimeException
{
    /** @param array<string, int|string> $names */
    public function __construct(public readonly string $reason, public readonly array $names = [], private readonly int $status = 422)
    {
        parent::__construct($reason);
    }

    /** The sentence alone, where a page shows why nothing can be done. */
    public function __toString(): string
    {
        return (string) trans("ext-proxy::ui.why.$this->reason", $this->names);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['reason' => $this->reason, 'names' => (object) $this->names, 'errors' => [['code' => 'Refused', 'status' => (string) $this->status, 'detail' => (string) trans("ext-proxy::ui.why.$this->reason", $this->names)]]], $this->status);
    }

    /** Expected, so not for the log of the panel. */
    public function report(): bool
    {
        return true;
    }
}
