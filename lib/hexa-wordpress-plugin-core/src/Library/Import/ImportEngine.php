<?php
/** Applies source records to a declared WordPress destination. */

namespace Hexa\PluginCore\Library\Import;

use Hexa\PluginCore\ActivityLog\ActivityLogConfig;
use Hexa\PluginCore\ActivityLog\ActivityLogEntry;
use Hexa\PluginCore\ActivityLog\ActivityLogger;
use Hexa\PluginCore\WpCronTasks\WpCronTask;
use Throwable;
use WP_Error;

/** Coordinates scheduled and manual imports through one matching and write path. */
final class ImportEngine {
    /** Shares the site's persistent activity log and import storage. */
    public function __construct(
        private readonly ImportStorage $storage,
        private readonly ActivityLogConfig $log
    ) {}

    /** Keeps an hourly job only while the host enables an external source. */
    public static function schedule( string $hook, bool $enabled ): bool {
        if ( ! $enabled ) {
            WpCronTask::unschedule_hook( $hook );
            return true;
        }
        return WpCronTask::schedule_existing( $hook, 'hourly', time() + HOUR_IN_SECONDS, [], false );
    }

    /** Runs one source and records any failures without logging source content. */
    public function run( SourceAdapter $source, ImportDestination $destination ): array|WP_Error {
        return $this->storage->with_lock(
            $destination->key,
            function () use ( $source, $destination ): array|WP_Error {
                try {
                    $result = $this->import( $source, $destination );
                } catch ( Throwable $error ) {
                    $result = new WP_Error( 'import_failed', 'The import could not finish.', [ 'exception' => get_class( $error ) ] );
                }

                $failed = is_wp_error( $result );
                $context = $failed ? [ 'reason' => $result->get_error_code() ] + (array) $result->get_error_data() : $result;
                ( new ActivityLogger( $this->log ) )->add( new ActivityLogEntry(
                    $failed ? $result->get_error_message() : 'Source sync finished.',
                    $context,
                    source: $source->source_namespace(),
                    level: $failed || ! empty( $context['failed'] ) ? 'error' : 'info'
                ) );
                return $result;
            }
        );
    }

    /** Explicitly links an existing post without changing its GUID, permalink or fields. */
    public function bind_existing( ImportDestination $destination, string $source, string $item_id, int $post_id ): bool|WP_Error {
        if ( '' === $source || '' === $item_id || $destination->post_type !== get_post_type( $post_id ) ) {
            return new WP_Error( 'invalid_binding', 'A permanent source ID, item ID, and post of the destination type are required.' );
        }

        return $this->storage->with_lock(
            $destination->key,
            function () use ( $destination, $source, $item_id, $post_id ): bool|WP_Error {
                $key = $this->storage->identity_key( $destination->key, $source );
                $identity = $this->storage->identity_value( $item_id );
                $existing = $this->storage->find_posts( $destination->post_type, $key, [ $identity ] );
                if ( isset( $existing[ $identity ] ) && $existing[ $identity ] !== $post_id ) {
                    return new WP_Error( 'identity_in_use', 'That source identity is already linked to another post.' );
                }
                $linked = get_post_meta( $post_id, $key, false );
                if ( [] !== $linked ) {
                    return [ $identity ] === $linked
                        ? true
                        : new WP_Error( 'post_already_linked', 'That post already has an item from this source.' );
                }
                try {
                    if ( $this->storage->bind_existing( $post_id, $key, $identity ) ) {
                        return true;
                    }
                } catch ( Throwable $error ) {
                    return new WP_Error( 'binding_failed', 'The source identity could not be saved.', [ 'exception' => get_class( $error ) ] );
                }
                return new WP_Error( 'binding_failed', 'The source identity could not be saved.' );
            }
        );
    }

    /** Validates the incoming batch and updates only records with a permanent identity. */
    private function import( SourceAdapter $source, ImportDestination $destination ): array|WP_Error {
        if ( ! post_type_exists( $destination->post_type ) || ! in_array( $destination->new_status, [ 'publish', 'draft' ], true ) ) {
            return new WP_Error( 'import_destination_unavailable', 'The import destination is unavailable.' );
        }
        if ( ! $this->storage->supports_transactions() ) {
            return new WP_Error( 'import_requires_innodb', 'The WordPress posts and postmeta tables must both use InnoDB for imports.' );
        }
        $source_namespace = $source->source_namespace();
        if ( '' === $source_namespace ) {
            return new WP_Error( 'invalid_source_namespace', 'The import source does not have a permanent namespace.' );
        }
        $items = $source->items();
        if ( is_wp_error( $items ) ) {
            return $items;
        }

        $result = [ 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0, 'issues' => [] ];
        $unique = [];
        $position = 0;
        foreach ( $items as $item ) {
            ++$position;
            if ( ! $item instanceof SourceItem || '' === $item->id ) {
                $this->issue( $result, 'skipped', 'missing_permanent_id', '', $position );
                continue;
            }
            $identity = $this->storage->identity_value( $item->id );
            if ( isset( $unique[ $identity ] ) ) {
                $this->issue( $result, 'skipped', 'repeated_source_id', $item->id );
                continue;
            }
            $unique[ $identity ] = $item;
        }

        $key = $this->storage->identity_key( $destination->key, $source_namespace );
        $existing = $this->storage->find_posts( $destination->post_type, $key, array_keys( $unique ) );
        $records = new ImportRecords( $this->storage );
        foreach ( $unique as $identity => $item ) {
            $post_id = $existing[ $identity ] ?? 0;
            if ( isset( $existing[ $identity ] ) && 0 === $post_id ) {
                $this->issue( $result, 'failed', 'conflicting_bindings', $item->id );
                continue;
            }
            if ( $post_id && 'trash' === get_post_status( $post_id ) ) {
                $this->issue( $result, 'skipped', 'post_trashed', $item->id );
                continue;
            }
            try {
                ++$result[ $records->apply( $destination, $item, $key, $identity, $post_id ) ];
            } catch ( Throwable $error ) {
                $this->issue( $result, 'failed', 'record_write_failed', $item->id, 0, get_class( $error ) );
            }
        }
        return $result;
    }

    /** Records a machine-readable reason and the item identity or its position in the source. */
    private function issue( array &$result, string $outcome, string $reason, string $item_id, int $position = 0, string $exception = '' ): void {
        ++$result[ $outcome ];
        $identity = '' !== $item_id ? [ 'id' => $item_id ] : [ 'position' => $position ];
        $result['issues'][] = [ 'outcome' => $outcome, 'reason' => $reason ] + $identity
            + ( '' !== $exception ? [ 'exception' => $exception ] : [] );
    }
}
