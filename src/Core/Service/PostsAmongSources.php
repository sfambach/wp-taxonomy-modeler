<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Role\RoleMap;

/**
 * The record's own posts as the first rows of its sources, when a reader looks at it (Stefan 2026-12-30, revision #48255: «Wieso ist
 * denn der extra? … es ist im Prinzip auch eine Quelle und ist dann Typ Beitrag. Und dann fällt die Überschrift Beiträge … weg»).
 *
 * ```mermaid
 * flowchart LR
 *   B["Beiträge (Adresse, Beschriftung)"] -->|"je Zeile"| Q["Quellen: Bezeichnung · Webseite · Kategorie «Eigener Beitrag»"]
 *   Q --> L["eine Tabelle «Quellen», Beiträge zuerst"]
 * ```
 *
 * Only the drawing changes: both fields keep their own values, and editing shows both as before. A post row has the post's address as
 * its website — so the link carries the post's state («Entwurf», D-1413) like every link to an own post — its caption as its name, and
 * the category «Eigener Beitrag». A record without both fields, or a site without the roles, draws as before.
 */
final class PostsAmongSources
{
    private function __construct(
        private readonly int $sources,
        private readonly int $posts,
        private readonly int $address,
        private readonly int $caption,
        private readonly int $label,
        private readonly int $website,
        private readonly int $category,
        private readonly int $ownPost,
    ) {
    }

    /** Null where the site lacks one of the roles — then nothing is merged. */
    public static function fromRoles(RoleMap $roles): ?self
    {
        $ids = [
            $roles->find('fields', 'sources'),
            $roles->find('fields', 'posts'),
            $roles->find('fields', 'medium_address'),
            $roles->find('fields', 'medium_caption'),
            $roles->find('fields', 'label'),
            $roles->find('fields', 'source_website'),
            $roles->find('fields', 'source_category'),
            $roles->find('values', 'category_own_post'),
        ];

        return in_array(null, $ids, true) ? null : new self(...array_map('intval', $ids));
    }

    /**
     * @param  list<Relation>                                                                        $shown the fields drawn
     * @param  array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>> $parts relation id → parts
     * @return array{0: list<Relation>, 1: array<int, list<array{id: int, nodeId: int, werte: array<int, TypedValue>, teile: array}>>}
     */
    public function merge(array $shown, array $parts): array
    {
        $sources = null;
        $posts   = false;

        foreach ($shown as $relation) {
            $sources = $relation->id === $this->sources ? $relation : $sources;
            $posts   = $posts || $relation->id === $this->posts;
        }

        if ($sources === null || ! $posts) {
            return [$shown, $parts];
        }

        $rows = [];

        foreach ($parts[$this->posts] ?? [] as $part) {
            $address = trim((string) ($part['werte'][$this->address] ?? TypedValue::nothing())->text);

            if ($address === '') {
                continue;
            }

            $caption = trim((string) ($part['werte'][$this->caption] ?? TypedValue::nothing())->text);
            $rows[]  = ['id' => $part['id'], 'nodeId' => $sources->toNodeId, 'werte' => [
                $this->label    => TypedValue::ofText($caption !== '' ? $caption : $address),
                $this->website  => TypedValue::ofText($address),
                $this->category => TypedValue::ofReference($this->ownPost),
            ], 'teile' => []];
        }

        unset($parts[$this->posts]);

        if ($rows !== []) {
            $parts[$this->sources] = [...$rows, ...($parts[$this->sources] ?? [])];
        }

        return [array_values(array_filter($shown, fn (Relation $relation): bool => $relation->id !== $this->posts)), $parts];
    }
}
