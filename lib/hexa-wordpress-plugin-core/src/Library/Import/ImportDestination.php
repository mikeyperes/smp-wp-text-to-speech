<?php
/** Declares where an import writes and how it maps incoming records. */

namespace Hexa\PluginCore\Library\Import;

use Closure;

/** Supplies a host-owned mapping without making the importer depend on the host. */
final class ImportDestination {
    /**
     * Declares a stable owner key and registered WordPress content type.
     *
     * @param Closure(SourceItem):array{post:array<string,string>,fields:array<string,mixed>} $map
     */
    public function __construct(
        public readonly string $key,
        public readonly string $post_type,
        public readonly string $new_status,
        public readonly Closure $map,
        public readonly array $initial_meta = []
    ) {}
}
