<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;

/**
 * Ranks the holdings an account connected through Plaid could stand for.
 *
 * Only a holding of a type the account looks like is ranked: the types its
 * description's keywords name (`finance.plaid_account_keywords`), and the one
 * Plaid's own type points to. The keywords count for more, as banks file
 * accounts loosely: a money market account can come as checking. Then words
 * the two share, the same bank, and the last four digits in the holding's
 * name put the likelier first. An account inside another goes by the outer
 * one's type, a 401(k) by its plan.
 */
class PlaidHoldingMatcher
{
    private const KEYWORD_TYPE = 4;

    private const PLAID_TYPE = 3;

    private const MASK = 3;

    private const SAME_BANK = 2;

    private const WORD_IN_NAME = 2;

    private const WORD_IN_TYPE = 1;

    /** Words that say nothing about which bank it is. */
    private const BANK_WORDS = ['bank', 'credit', 'union', 'federal', 'national', 'fcu', 'cu', 'fsb', 'na', 'the', 'of', 'and', 'first', 'financial'];

    /**
     * The likely holdings, best first. `is_likely` when the bank or the last
     * four digits agree too, enough to pick it for the user to check.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return Collection<int, array{holding_id: int, is_likely: bool}>
     */
    public function rank(PlaidAccount $account, PlaidItem $item, Collection $holdings): Collection
    {
        $description = $this->normalized("{$account->name} {$account->official_name}");
        $words = $this->words($description);
        $keywordTypes = $this->keywordTypes($description, $account->suggested_type);

        return $holdings->map(function (Holding $holding) use ($account, $item, $words, $keywordTypes): ?array {
            $type = $holding->parent?->type ?? $holding->type;
            $typeScore = match (true) {
                in_array($type, $keywordTypes, true) => self::KEYWORD_TYPE,
                $type === $account->suggested_type => self::PLAID_TYPE,
                default => 0,
            };

            if ($typeScore === 0) {
                return null;
            }

            $inName = array_intersect($words, $this->words($this->normalized($holding->full_name)));
            $inType = array_diff(array_intersect($words, $this->words($this->normalized($holding->type_label))), $inName);
            $isSameBank = $this->isSameBank($item->institution_name, $holding->institution ?? $holding->parent?->institution);
            $hasMask = filled($account->mask) && str_contains($holding->full_name, $account->mask);

            return [
                'holding_id' => $holding->id,
                'is_likely' => $isSameBank || $hasMask,
                'score' => $typeScore + count($inName) * self::WORD_IN_NAME + count($inType) * self::WORD_IN_TYPE
                    + ($isSameBank ? self::SAME_BANK : 0) + ($hasMask ? self::MASK : 0),
            ];
        })->filter()->sortByDesc('score')->values()
            ->map(fn (array $ranked): array => ['holding_id' => $ranked['holding_id'], 'is_likely' => $ranked['is_likely']]);
    }

    /**
     * The holding types the description names. A phrase is used up by the
     * first type to claim it, so "health savings" isn't also savings; types
     * on the other side from Plaid's (a card at a checking account) are out.
     *
     * @return list<string>
     */
    private function keywordTypes(string $description, ?string $plaidType): array
    {
        $side = $plaidType === null ? null : config("finance.holding_types.{$plaidType}.side");
        $rest = " {$description} ";
        $types = [];

        foreach (config('finance.plaid_account_keywords') as $keyword => $type) {
            if (! str_contains($rest, " {$keyword} ")) {
                continue;
            }

            $rest = str_replace(" {$keyword} ", ' | ', $rest);

            if ($side === null || config("finance.holding_types.{$type}.side") === $side) {
                $types[] = $type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Whether two spellings are one bank: every telling word of one is in the
     * other ("Ascend FCU", "Ascend Federal Credit Union").
     */
    private function isSameBank(?string $one, ?string $other): bool
    {
        $one = $this->normalized($one ?? '');
        $other = $this->normalized($other ?? '');

        if ($one === '' || $other === '') {
            return false;
        }

        $oneWords = array_diff(explode(' ', $one), self::BANK_WORDS);
        $otherWords = array_diff(explode(' ', $other), self::BANK_WORDS);

        if ($oneWords === [] || $otherWords === []) {
            return $one === $other;
        }

        return array_diff($oneWords, $otherWords) === [] || array_diff($otherWords, $oneWords) === [];
    }

    /** Lower case words, one space apart, "401(k)" as "401k". */
    private function normalized(string $text): string
    {
        return str($text)->lower()->replace(['(', ')', "'"], '')->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->toString();
    }

    /**
     * The words worth comparing.
     *
     * @return list<string>
     */
    private function words(string $normalized): array
    {
        return array_values(array_unique(array_filter(explode(' ', $normalized), fn (string $word): bool => strlen($word) > 2 && $word !== 'account')));
    }
}
