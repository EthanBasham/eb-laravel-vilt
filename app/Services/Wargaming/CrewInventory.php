<?php

namespace App\Services\Wargaming;

use Illuminate\Support\Collection;
use App\Models\WotAccount;
use App\Models\WotCrewBook;
use App\Models\WotRecruit;
use App\Models\WotRecruitGroup;

/**
 * The two stockpiles behind a crew: the recruits roster and the books.
 *
 * Recruits are a list of rows, one per recruit. Books are rendered as a full
 * grid — every book against every nation — while the database holds only the
 * cells that have been edited, so most of this class lays the stored
 * quantities over the lists in config and hands back something the page can
 * draw without knowing which cells happen to exist.
 *
 * That is also what keeps the two in step: the config list is the order on the
 * page, the keys the form requests validate against, and the set of cells a
 * total is taken over.
 */
class CrewInventory
{
    /**
     * @return array<string, mixed>
     */
    public function for(WotAccount $account): array
    {
        return [
            'recruits' => $this->recruits($account),
            'recruit_groups' => $this->recruitGroups($account),
            'books' => $this->books($account),
        ];
    }

    /**
     * The barracks, one row per recruit, in the roster's default order.
     *
     * @return list<array<string, mixed>>
     */
    private function recruits(WotAccount $account): array
    {
        return $account->recruits()
            ->inDefaultOrder()
            ->get()
            ->map(fn (WotRecruit $recruit): array => [
                'id' => $recruit->id,
                'wot_recruit_group_id' => $recruit->wot_recruit_group_id,
                'name' => $recruit->name,
                'nation' => $recruit->nation,
                'gender' => $recruit->gender,
                'zero_skills' => $recruit->zero_skills,
                'skills' => $recruit->skills,
                'crew_role' => $recruit->crew_role,
                'type' => $recruit->type,
            ])
            ->all();
    }

    /**
     * The named groups recruits are dragged into, oldest first.
     *
     * @return list<array{id: int, name: string}>
     */
    private function recruitGroups(WotAccount $account): array
    {
        return $account->recruitGroups()
            ->inDefaultOrder()
            ->get()
            ->map(fn (WotRecruitGroup $group): array => ['id' => $group->id, 'name' => $group->name])
            ->all();
    }

    /**
     * The books, as nations down and types across.
     *
     * 'universal' is a row rather than a column: a universal book is the same
     * booklet, guide or manual as a national one, held without a nation
     * attached, so it belongs under the nations rather than beside the types.
     *
     * The two special items follow it with a single count each, which lands in
     * the same total column the book rows end with — there is no type for them
     * to sit under.
     *
     * @return array<string, mixed>
     */
    private function books(WotAccount $account): array
    {
        $held = WotCrewBook::where('wot_account_id', $account->id)
            ->get()
            ->keyBy(fn (WotCrewBook $book): string => "{$book->book_type}:{$book->nation}");

        $types = collect((array) config('wargaming.crew_books'))
            ->map(fn (array $book, string $key): array => ['key' => $key, ...$book])
            ->values();

        $rows = $this->bookRows($types, $held);

        return [
            'types' => $types->all(),
            'rows' => $rows->all(),
            'specials' => $this->specials($held)->all(),
            'totals' => $this->bookTotals($types, $rows),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $types
     * @param  Collection<string, WotCrewBook>  $held
     * @return Collection<int, array<string, mixed>>
     */
    private function bookRows(Collection $types, Collection $held): Collection
    {
        // The nations in tech-tree order, then the stack that spends anywhere.
        $nations = collect((array) config('wargaming.nations'))
            ->map(fn (string $label, string $nation): array => ['nation' => $nation, 'label' => $label])
            ->values()
            ->push(['nation' => WotCrewBook::UNIVERSAL, 'label' => 'Universal']);

        return $nations->map(function (array $nation) use ($types, $held): array {
            $quantities = $types->mapWithKeys(fn (array $type): array => [
                $type['key'] => (int) ($held->get("{$type['key']}:{$nation['nation']}")?->quantity ?? 0),
            ]);

            /*
             * Counts only. What a row is worth is quantity times the XP of each
             * book, and the page works that out for itself so a row re-totals
             * the moment a cell is typed into rather than after the round trip
             * — the same bargain the grinding boards strike with their own
             * footers.
             */
            return [...$nation, 'quantities' => $quantities->all()];
        });
    }

    /**
     * @param  Collection<string, WotCrewBook>  $held
     * @return Collection<int, array<string, mixed>>
     */
    private function specials(Collection $held): Collection
    {
        return collect((array) config('wargaming.crew_book_specials'))
            ->map(fn (string $name, string $key): array => [
                'key' => $key,
                'name' => $name,
                // Stored under 'universal' like the books they sit beneath:
                // neither is tied to a nation, and the column they land in is
                // the books' total column.
                'quantity' => (int) ($held->get("{$key}:".WotCrewBook::UNIVERSAL)?->quantity ?? 0),
            ])
            ->values();
    }

    /**
     * Column sums: how many of each book, how many altogether, and what the
     * whole shelf is worth.
     *
     * The two figures answer different questions and the page shows both. The
     * panel counts books, because that is what you hold; the table totals XP,
     * because a manual and a booklet are not one book each in any sense that
     * matters — one is worth twelve and a half of the other.
     *
     * Books only. The specials are counted in none of it: a Personal Training
     * Manual is not a booklet, a guide or a manual, and has no per-member XP to
     * be worth anything in this reckoning.
     *
     * @param  Collection<int, array<string, mixed>>  $types
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function bookTotals(Collection $types, Collection $rows): array
    {
        $counts = $types->mapWithKeys(fn (array $type): array => [
            $type['key'] => (int) $rows->sum(fn (array $row): int => $row['quantities'][$type['key']]),
        ]);

        return [
            ...$counts->all(),
            'books' => (int) $counts->sum(),
            // Per crew member, which is how a book's value is quoted: each one
            // gives its XP to every seat in the set it is spent on.
            'xp' => (int) $types->sum(fn (array $type): int => $counts[$type['key']] * $type['xp']),
        ];
    }
}
