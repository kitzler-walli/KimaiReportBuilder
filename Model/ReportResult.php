<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Model;

final class ReportResult
{
    /**
     * @param string[] $groups the grouping levels that were applied, outermost first
     */
    public function __construct(
        public readonly ReportGroup $root,
        public readonly \DateTimeInterface $begin,
        public readonly \DateTimeInterface $end,
        public readonly array $groups,
        public readonly bool $showEntries,
        public readonly bool $showDescriptions,
        public readonly bool $showRevenue,
        public readonly bool $showCost,
        public readonly bool $showProfit,
        public readonly int $rounding,
        /** money columns were requested, but the viewer is not allowed to see rates */
        public readonly bool $moneyHidden,
        /** the viewer only sees a part of the users that the report asks for */
        public readonly bool $usersRestricted,
        /** too many entries to list them all, the totals are still complete */
        public readonly bool $entriesTruncated,
        /** grouped by tag and some entries have several tags: they are counted under each of their tags */
        public readonly bool $tagsCountedTwice = false,
    ) {
    }

    public function hasMoney(): bool
    {
        return $this->showRevenue || $this->showCost || $this->showProfit;
    }

    public function isEmpty(): bool
    {
        return $this->root->entryCount === 0;
    }

    /**
     * Flattens the tree for rendering: every group in display order.
     *
     * @return ReportGroup[]
     */
    public function getFlatGroups(): array
    {
        $flat = [];
        $walk = static function (ReportGroup $group) use (&$flat, &$walk): void {
            foreach ($group->children as $child) {
                $flat[] = $child;
                $walk($child);
            }
        };
        $walk($this->root);

        return $flat;
    }
}
