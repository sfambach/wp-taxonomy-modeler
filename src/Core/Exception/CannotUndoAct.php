<?php declare(strict_types=1);

namespace Taxmod\Core\Exception;

/**
 * An act that cannot be taken back as a whole — and the reason, so nothing is undone in part without a word.
 *
 * ⚠️ **The guard is the point** ([D-1410](../../../docs/NewConcept/90-decision-log.md), OQ-137): *taking an act back is right only
 * if nothing else wrote the same rows since. If another act did, the undo is refused and names that act — undo it first, or leave
 * both.*
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class CannotUndoAct extends DomainError
{
    public static function unknown(int $act): self
    {
        return new self(sprintf('There is no change number %d.', $act));
    }

    public static function stillOpen(int $act): self
    {
        return new self(sprintf('Change %d is the one running now; it can be taken back once it is done.', $act));
    }

    public static function hiddenSetting(int $act, string $option): self
    {
        return new self(sprintf('Change %d changed the setting %s, whose value is secret and was not recorded; set it again by hand.', $act, $option));
    }

    public static function nothingToTakeBack(int $act): self
    {
        return new self(sprintf('Change %d left nothing that can be taken back — it is older than undo (before 0.2.121), or it wrote nothing.', $act));
    }

    /** @param list<int> $laterActs */
    public static function writtenSince(int $act, array $laterActs): self
    {
        $named = array_filter($laterActs, static fn (int $later): bool => $later > 0);

        return new self($named === []
            ? sprintf('Change %d cannot be taken back: the same data was changed since, by a change without a number.', $act)
            : sprintf('Change %d cannot be taken back: the same data was changed since by change %s. Take that back first.', $act, implode(', ', $named)));
    }

    /**
     * D-1701: records the undo would remove are pointed at by records it would leave — the pointers would point nowhere.
     *
     * @param list<array{record: int, refers_to: int, act: int}> $referrers
     */
    public static function referencedSince(int $act, array $referrers): self
    {
        $named = array_map(
            static fn (array $r): string => sprintf('#%d → #%d%s', $r['record'], $r['refers_to'], $r['act'] > 0 ? sprintf(' (change %d)', $r['act']) : ''),
            $referrers
        );

        return new self(sprintf(
            'Change %d cannot be taken back: records it created are referenced since by %s. Take those back first, or cancel them.',
            $act,
            implode(', ', $named)
        ));
    }

    /**
     * Gesamttest 2.0 Lauf 8: a node the undo would remove still holds records — they would stand without a node.
     *
     * @param list<array{node: int, records: int, acts: list<int>}> $nodes
     */
    public static function nodeHoldsRecords(int $act, array $nodes): self
    {
        $named = array_map(
            static fn (array $n): string => sprintf('node %d: %d records%s', $n['node'], $n['records'], $n['acts'] === [] ? '' : sprintf(' (written by change %s)', implode(', ', array_slice($n['acts'], 0, 10)))),
            $nodes
        );

        return new self(sprintf('Change %d cannot be taken back: the node it created still holds records — %s. Take those changes back first, or remove the records.', $act, implode('; ', $named)));
    }

    /** D-1701: a module refused, with its own reason (a booking is cancelled, not removed). */
    public static function vetoed(int $act, string $reason): self
    {
        return new self(sprintf('Change %d cannot be taken back: %s', $act, $reason));
    }

    public static function touchesTheModel(int $act): self
    {
        return new self(sprintf('Change %d changed the model, not only records; it can be taken back only with the right to change the model.', $act));
    }
}
