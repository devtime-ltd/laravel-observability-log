<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use Illuminate\Http\Request;

/** How many lookups one request may still build, across every entry it posts. */
class BuildBudget
{
    private const ATTRIBUTE = 'observability-log.source-map-builds';

    public function __construct(private int $left) {}

    public static function of(Request $request): self
    {
        $budget = $request->attributes->get(self::ATTRIBUTE);

        if (! $budget instanceof self) {
            $request->attributes->set(self::ATTRIBUTE, $budget = new self(SourceMapSettings::buildsPerRequest()));
        }

        return $budget;
    }

    public function isSpent(): bool
    {
        return $this->left < 1;
    }

    public function spend(): void
    {
        $this->left--;
    }
}
