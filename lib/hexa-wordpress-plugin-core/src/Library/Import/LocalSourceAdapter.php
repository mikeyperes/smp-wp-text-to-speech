<?php
/** Represents records authored directly in their destination. */

namespace Hexa\PluginCore\Library\Import;

/** Makes local editing a source without reimporting its existing records. */
final class LocalSourceAdapter implements SourceAdapter {
    /** Labels the native destination editor. */
    public function source_namespace(): string {
        return 'local';
    }

    /** Distinguishes native editing from external ingestion. */
    public function is_local(): bool {
        return true;
    }

    /** Local records already exist in WordPress, so there is nothing to copy. */
    public function items(): iterable {
        return [];
    }
}
