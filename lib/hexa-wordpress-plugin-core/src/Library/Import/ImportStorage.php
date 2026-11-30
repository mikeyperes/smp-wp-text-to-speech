<?php
/** Persists exact source bindings and field ownership for WordPress records. */

namespace Hexa\PluginCore\Library\Import;

use Closure;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Query;

/** Shares one transactional storage path between new and existing records. */
final class ImportStorage {
    /** Gives manual and scheduled imports to this destination a single writer. */
    public function with_lock( string $destination, Closure $run ): mixed {
        global $wpdb;

        // Connection-scoped locks are released even if the import process terminates.
        $lock = 'hexa_import_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->posts . ':' . $destination ), 0, 48 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
            return new WP_Error( 'import_busy', 'Another import is running or the database lock is unavailable.' );
        }
        try {
            return $run();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /** Requires both WordPress tables to support an atomic post and binding insert. */
    public function supports_transactions(): bool {
        global $wpdb;

        return 2 === (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s) AND ENGINE = 'InnoDB'",
                $wpdb->posts,
                $wpdb->postmeta
            )
        );
    }

    /** Gives a post only one identity in a given destination and source namespace. */
    public function identity_key( string $destination, string $source ): string {
        return '_hexa_import_identity_' . $this->scope( $destination, $source );
    }

    /** Encodes an exact ID without WordPress meta collation or length affecting the comparison. */
    public function identity_value( string $item ): string {
        return hash( 'sha256', $item );
    }

    /** Uses WordPress queries to find exact bindings, including editorially trashed posts. */
    public function find_posts( string $post_type, string $key, array $identities ): array {
        global $wpdb;

        $posts = [];
        foreach ( array_chunk( $identities, 250 ) as $batch ) {
            $query = new WP_Query( [
                'post_type' => $post_type,
                'post_status' => array_values( get_post_stati() ),
                'posts_per_page' => -1,
                'no_found_rows' => true,
                'ignore_sticky_posts' => true,
                'suppress_filters' => true,
                'update_post_term_cache' => false,
                'meta_query' => [ [ 'key' => $key, 'value' => $batch, 'compare' => 'IN' ] ],
            ] );
            if ( '' !== $wpdb->last_error ) {
                throw new RuntimeException( 'WordPress could not look up import bindings.' );
            }
            foreach ( $query->posts as $post ) {
                $bindings = get_post_meta( $post->ID, $key, false );
                foreach ( array_intersect( $bindings, $batch ) as $identity ) {
                    // Damaged or duplicate bindings fail closed instead of selecting a post.
                    $conflict = 1 !== count( $bindings ) || array_key_exists( $identity, $posts );
                    $posts[ $identity ] = $conflict ? 0 : (int) $post->ID;
                }
            }
        }
        return $posts;
    }

    /** Atomically creates a private draft and its durable source binding. */
    public function insert_draft( array $post, string $key, string $identity ): int {
        global $wpdb;

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            throw new RuntimeException( 'The import transaction could not start.' );
        }

        $id = 0;
        try {
            $post['meta_input'][ $key ] = $identity;
            $inserted = wp_insert_post( wp_slash( $post ), true, false );
            if ( is_wp_error( $inserted ) || ! $inserted ) {
                throw new RuntimeException( 'WordPress rejected the imported draft.' );
            }
            $id = (int) $inserted;
            if ( $identity !== get_post_meta( $id, $key, true ) || false === $wpdb->query( 'COMMIT' ) ) {
                throw new RuntimeException( 'The draft and its source binding could not be committed.' );
            }
            return $id;
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            if ( $id ) {
                clean_post_cache( $id );
                wp_cache_delete( $id, 'posts' );
                wp_cache_delete( $id, 'post_meta' );
            }
            throw $error;
        }
    }

    /** Reads the source's last written values and the editor's overrides. */
    public function state( int $post_id, string $key ): array {
        $state = get_post_meta( $post_id, $this->state_key( $key ), true );
        return is_array( $state ) ? $state : [ 'ready' => false, 'values' => [], 'edited' => [] ];
    }

    /** Journals field decisions so interrupted runs can resume without losing ownership. */
    public function save( int $post_id, string $key, array $state ): void {
        if ( ! update_post_meta( $post_id, $this->state_key( $key ), wp_slash( $state ) )
            && $this->state( $post_id, $key ) !== $state ) {
            throw new RuntimeException( 'The import ownership record could not be saved.' );
        }
    }

    /** Marks a successfully linked editorial record as already initialized. */
    public function bind_existing( int $post_id, string $key, string $identity ): bool {
        $this->save( $post_id, $key, [ 'ready' => true, 'values' => [], 'edited' => [] ] );
        return (bool) add_post_meta( $post_id, $key, $identity, true );
    }

    /** Keeps ownership isolated when a post is explicitly linked to different sources. */
    private function state_key( string $identity_key ): string {
        return str_replace( '_identity_', '_state_', $identity_key );
    }

    /** Produces a compact namespace from the host's stable destination and source keys. */
    private function scope( string $destination, string $source ): string {
        return hash( 'sha256', serialize( [ $destination, $source ] ) );
    }
}
