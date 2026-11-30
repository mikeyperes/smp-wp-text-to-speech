<?php
/** Applies source records to a declared WordPress destination. */

namespace Hexa\PluginCore\Library\Import;

use Hexa\PluginCore\ActivityLog\ActivityLogEntry;
use Hexa\PluginCore\ActivityLog\ActivityLogger;
use Hexa\PluginCore\WpCronTasks\WpCronTask;
use RuntimeException;
use Throwable;
use WP_Error;

/** Coordinates scheduled and manual imports through the same matching and write path. */
final class ImportEngine {
    /** Shares the site's persistent activity log and import storage. */
    public function __construct(
        private readonly ImportStorage $storage,
        private readonly ActivityLogger $log
    ) {}

    /** Keeps an hourly job only while the host has an enabled external source. */
    public static function schedule( string $hook, bool $enabled ): bool {
        if ( ! $enabled ) {
            WpCronTask::unschedule_hook( $hook );
            return true;
        }
        return WpCronTask::schedule_existing( $hook, 'hourly', time() + HOUR_IN_SECONDS, [], false );
    }

    /** Runs one source and records an outcome without exposing raw source data. */
    public function run( SourceAdapter $source, ImportDestination $destination ): array|WP_Error {
        $counts = [ 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0 ];
        try {
            $result = $this->storage->with_lock(
                $destination->key,
                fn(): array|WP_Error => $this->import( $source, $destination, $counts )
            );
        } catch ( Throwable $error ) {
            $result = new WP_Error( 'import_failed', 'The import could not finish.' );
        }

        // Busy requests leave the active writer's run history intact.
        if ( ! is_wp_error( $result ) || 'import_busy' !== $result->get_error_code() ) {
            $this->log->add( new ActivityLogEntry(
                is_wp_error( $result ) ? $result->get_error_message() : 'Source sync finished.',
                is_wp_error( $result ) ? [ 'reason' => $result->get_error_code() ] : $result,
                source: $source->source_namespace(),
                level: is_wp_error( $result ) || ! empty( $result['failed'] ) ? 'error' : 'info'
            ) );
        }

        return $result;
    }

    /** Reads and matches the batch before changing any destination records. */
    private function import( SourceAdapter $source, ImportDestination $destination, array $counts ): array|WP_Error {
        if ( $source->is_local() ) {
            return $counts;
        }
        if ( ! post_type_exists( $destination->post_type ) || ! in_array( $destination->new_status, [ 'publish', 'draft' ], true ) ) {
            return new WP_Error( 'import_destination_unavailable', 'The import destination is unavailable.' );
        }
        $items = $source->items();
        if ( is_wp_error( $items ) ) {
            return $items;
        }

        $unique = [];
        $source_namespace = $source->source_namespace();
        if ( '' === $source_namespace ) {
            return new WP_Error( 'invalid_source_namespace', 'The import source does not have a permanent namespace.' );
        }
        foreach ( $items as $item ) {
            if ( ! $item instanceof SourceItem || '' === $item->id ) {
                ++$counts['skipped'];
                continue;
            }
            $guid = $this->storage->guid( $destination->key, $source_namespace, $item->id );
            if ( isset( $unique[ $guid ] ) ) {
                ++$counts['skipped'];
                continue;
            }
            $unique[ $guid ] = $item;
        }

        $existing = $this->storage->find_posts( $destination->post_type, array_keys( $unique ) );
        $records = new ImportRecords( $this->storage );
        foreach ( $unique as $guid => $item ) {
            try {
                $id = $existing[ $guid ] ?? 0;
                if ( $id && 'trash' === get_post_status( $id ) ) {
                    ++$counts['skipped'];
                    continue;
                }
                ++$counts[ $records->apply( $destination, $item, $guid, $id ) ];
            } catch ( RuntimeException $error ) {
                ++$counts['failed'];
            }
        }
        return $counts;
    }
}
