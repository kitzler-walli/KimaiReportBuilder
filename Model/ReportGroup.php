<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Model;

/**
 * One node of the result tree: a group (e.g. one customer) with its totals, sub-groups and entries.
 */
final class ReportGroup
{
    /** seconds, after rounding */
    public int $duration = 0;
    public float $revenue = 0.0;
    public float $cost = 0.0;
    public int $entryCount = 0;
    /** @var array<string, true> currencies of all entries in this group */
    public array $currencies = [];
    /** @var array<int|string, ReportGroup> by group key; PHP turns numeric keys like "12" into integers */
    public array $children = [];
    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public function __construct(
        public readonly string $type,
        public readonly string $key,
        public string $label,
        public readonly int $level,
        public ?string $color = null,
    ) {
    }

    public function getProfit(): float
    {
        return $this->revenue - $this->cost;
    }

    /**
     * The currency if all entries share one, null if there are several (or no entries).
     */
    public function getCurrency(): ?string
    {
        return \count($this->currencies) === 1 ? (string) array_key_first($this->currencies) : null;
    }

    public function hasMixedCurrencies(): bool
    {
        return \count($this->currencies) > 1;
    }
}
