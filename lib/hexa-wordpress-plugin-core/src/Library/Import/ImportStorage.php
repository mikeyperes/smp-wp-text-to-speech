<?php
/** Persists import identity and field ownership for WordPress records. */

namespace Hexa\PluginCore\Library\Import;

use Closure;
use RuntimeException;
use WP_Error;

/** Centralizes storage and locking so scheduled and manual imports use the same bindings. */
final class ImportStorage {
    private const STATE_META_KEY = '_hexa_import_state';

    /** Gives concurrent imports on this site and destination a single writer. */
    public function with_lock( string $destination, Closure $run ): array|WP_Error {
        global $wpdb;

        // Advisory locks are connection-scoped, so an interrupted request cannot strand the lock.
        $lock = 'hexa_import_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->posts . ':' . $destination ), 0, 48 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
            return new WP_Error( 'import_busy', 'Another import is running or the database lock is unavailable.' );
        }
        try {
            return $run();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /** Builds an opaque identifier that is stored atomically with the post itself. */
    public function guid( string $destination, string $source, string $item ): string {
        return 'urn:hexa-import:' . hash( 'sha256', serialize( [ $destination, $source, $item ] ) );
    }

    /** Looks up one batch of exact identifiers, including trashed posts to respect editorial removals. */
    public function find_posts( string $post_type, array $guids ): array {
        global $wpdb;

        $posts = [];
        foreach ( array_chunk( $guids, 250 ) as $batch ) {
            $placeholders = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, guid FROM {$wpdb->posts} WHERE post_type = %s AND guid IN ({$placeholders}) ORDER BY ID",
                    array_merge( [ $post_type ], $batch )
                ),
                ARRAY_A
            );
            if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
                throw new RuntimeException( 'The import identity lookup failed.' );
            }
            foreach ( $rows as $row ) {
                $posts[ $row['guid'] ] ??= (int) $row['ID'];
            }
        }
        return $posts;
    }

    /** Reads the values most recently written by the importer and the editor's overrides. */
    public function state( int $post_id ): array {
        $state = get_post_meta( $post_id, self::STATE_META_KEY, true );
        return is_array( $state ) ? $state : [ 'ready' => false, 'values' => [], 'edited' => [] ];
    }

    /** Saves ownership by field so later source changes only replace importer-owned values. */
    public function save( int $post_id, array $state ): void {
        if ( ! update_post_meta( $post_id, self::STATE_META_KEY, wp_slash( $state ) )
            && $this->state( $post_id ) !== $state ) {
            throw new RuntimeException( 'The import ownership record could not be saved.' );
        }
    }
}
