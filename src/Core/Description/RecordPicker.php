<?php declare(strict_types=1);

namespace Taxmod\Core\Description;

/**
 * The choice of one record for a field: in a dialog (D-791), or by a search the edge answers (D-958), beside it the chosen record
 * to open (D-1255) and the bin that clears the choice (D-1011, D-1138).
 *
 * @see docs/pakete/renderer-ereignisse/umsetzung-2026-11.md
 */
final class RecordPicker implements Describes
{
    private function __construct(
        public readonly ?DialogBox $dialog,
        public readonly bool $taken,
        public readonly ?string $href,
        public readonly string $openWord,
        public readonly string $clearWord,
        public readonly string $name = '',
        public readonly string $form = '',
        public readonly ?int $chosen = null,
        public readonly string $word = '',
        public readonly string $searchWord = '',
        public readonly string $treeWord = '',
        public readonly bool $wrap = false,
        public readonly string $opens = '',
        public readonly int $under = 0,
        /** @var list<string> D-1590 (3): the criteria the search opens with, each removable */
        public readonly array $chips = [],
        /** @var array<string, string> D-1619: what this use asks of the one tree dialog — search, branch, ok, choose, title */
        public readonly array $browse = [],
    ) {
    }

    public static function inDialog(DialogBox $dialog, bool $taken, ?string $href, string $openWord, string $clearWord): self
    {
        return new self($dialog, $taken, $href, $openWord, $clearWord);
    }

    /**
     * A node choice in a dialog that may stay empty, in the same shell as the record choice: the bin clears it (D-851, D-1511 rule 3).
     * The name and form carry the empty radio the bin checks — the node tree has none of its own.
     */
    public static function aroundNodeDialog(DialogBox $dialog, bool $taken, string $clearWord, string $name, string $form): self
    {
        return new self($dialog, $taken, null, '', $clearWord, $name, $form);
    }

    /**
     * ⚠️ *The tree beside the search carries no tree: the script fetches nodes and records when it is pressed (D-1011).*
     *
     * @param array<string, string> $words open, clear, search, tree
     * @param bool   $wrap  the chosen word breaks into lines instead of ending in «…» (D-1448)
     * @param string $opens the id of a dialog switch the chosen word opens — a module's own view of the record (D-1111, D-1488)
     * @param int    $under the node the edge searches under — 0 is all of `Model` (D-958), otherwise the field's target (D-1587)
     * @param list<string> $chips D-1590 (3): the criteria the search opens with after the choice is cleared
     * @param array<string, string> $browse D-1619: the one tree dialog with this use's options — `search` and `branch` (own
     *        addresses, e.g. stock with its places), `ok` (a confirming button's word), `choose` (`stock`: a place is chosen, not the
     *        material), `title`; D-1642: `demands` (the composition taking the demands) and `guide` (the record whose key values
     *        are the chips); F26b: `create` (the word «Create «%s»») and `new` (the tooltip of the «+») — a record is created in the tree dialog;
     *        `also` (Stefan 30.12.): the word of a second button beside «Apply», reported as the event `taxmod-browse-also`
     */
    public static function bySearch(string $name, string $form, ?int $chosen, string $word, ?string $href, array $words, bool $wrap = false, string $opens = '', int $under = 0, array $chips = [], array $browse = []): self
    {
        return new self(
            null,
            $chosen !== null,
            $href,
            (string) ($words['open'] ?? ''),
            (string) ($words['clear'] ?? ''),
            $name,
            $form,
            $chosen,
            $word,
            (string) ($words['search'] ?? ''),
            (string) ($words['tree'] ?? ''),
            $wrap,
            $opens,
            $under,
            $chips,
            array_intersect_key($browse, array_flip(['search', 'branch', 'ok', 'choose', 'title', 'demands', 'guide', 'create', 'new', 'mask', 'mask-name', 'also']))
        );
    }

    public function toArray(): array
    {
        return [
            'record_picker' => $this->dialog?->toArray(),
            'taken'         => $this->taken,
            'href'          => $this->href,
            'open_word'     => $this->openWord,
            'clear_word'    => $this->clearWord,
            'name'          => $this->name,
            'form'          => $this->form,
            'chosen'        => $this->chosen,
            'word'          => $this->word,
            'search_word'   => $this->searchWord,
            'tree_word'     => $this->treeWord,
            'wrap'          => $this->wrap,
            'opens'         => $this->opens,
            'under'         => $this->under,
            'chips'         => $this->chips,
            'browse'        => $this->browse,
        ];
    }
}
