<?php
/** Describes a source record independently of its WordPress destination. */

namespace Hexa\PluginCore\Library\Import;

/** Carries a permanent source identifier and its normalized data. */
final class SourceItem {
    /** Keeps the identifier separate from changeable record attributes. */
    public function __construct(
        public readonly string $id,
        public readonly array $data
    ) {}
}
