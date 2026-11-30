<?php
/** Defines the public interface for import sources. */

namespace Hexa\PluginCore\Library\Import;

use WP_Error;

/** Supplies stable identities and records to any declared import destination. */
interface SourceAdapter {
    /** Identifies the source instance without relying on any individual item. */
    public function source_namespace(): string;

    /** States whether the existing WordPress editor already writes the destination. */
    public function is_local(): bool;

    /** @return iterable<SourceItem>|WP_Error Records, or a failure before any writes. */
    public function items(): iterable|WP_Error;
}
