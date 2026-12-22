<?php declare(strict_types=1);

namespace Taxmod\Core\Description;

/**
 * A field that refers to several records: a line per reference, each with «insert» and «remove», and beside it the record dialog
 * whose ticks become lines (D-1078).
 *
 * @see docs/pakete/renderer-ereignisse/umsetzung-2026-11.md
 */
final class ReferenceList implements Describes
{
    /** @param list<Choosing> $lines */
    public function __construct(
        /** The one name every line submits under; an empty one stands first, so removing the last line still writes. */
        public readonly string $name,
        public readonly string $form,
        public readonly array $lines,
        public readonly string $insertWord,
        public readonly string $removeWord,
        /** The record dialog; `null`: none. */
        public readonly ?RecordBrowser $browser = null,
        public readonly string $fieldName = '',
        public readonly string $searchWord = '',
        public readonly string $okWord = '',
        public readonly string $cancelWord = '',
        /**
         * Stefan 22.12. («Ich kann keine Versandart wählen», «Plus legt nur eine neue Zeile an»): the target holds no record yet, so there
         * is nothing to choose. Instead of a grey, empty line whose «+» only adds another empty line, the field says so (no silent lock)
         * and leads to where one is made. Empty: the lines as usual.
         */
        public readonly string $noneYet = '',
        /** Where a record of the target is made (the module's page, RECORD_CREATE_FILTER); empty: no way from here. */
        public readonly string $createAt = '',
        public readonly string $createWord = '',
    ) {
    }

    public function toArray(): array
    {
        return [
            'reference_list' => array_map(static fn (Choosing $c): array => $c->toArray(), $this->lines),
            'name'           => $this->name,
            'form'           => $this->form,
            'insert_word'    => $this->insertWord,
            'remove_word'    => $this->removeWord,
            'field_name'     => $this->fieldName,
            'browser'        => $this->browser?->toArray(),
            'search_word'    => $this->searchWord,
            'ok_word'        => $this->okWord,
            'cancel_word'    => $this->cancelWord,
            'none_yet'       => $this->noneYet,
            'create_at'      => $this->createAt,
            'create_word'    => $this->createWord,
        ];
    }
}
