<?php declare(strict_types=1);

namespace Taxmod\Core\Model;

/**
 * Who stands behind a change: a person, an AI agent, or a process that runs without either (Idealbild «Ehrliche Automatik», D-1690).
 *
 * ⚠️ *Three kinds and no fourth «unknown»: a change written before the kind was recorded has no kind at all (`null`), and a reader
 * says so instead of guessing one.*
 *
 * @see docs/NewConcept/90-decision-log.md D-296
 */
enum ActorKind: string
{
    case Human   = 'human';
    case Ai      = 'ai';
    case Process = 'process';
}
