<?php
/** Checks the importer through real WordPress posts, fields and transactions on a test site. */

namespace Hexa\PluginCore\Tests;

use Hexa\PluginCore\ActivityLog\ActivityLogConfig;
use Hexa\PluginCore\ActivityLog\ActivityLogger;
use Hexa\PluginCore\Fields\Field;
use Hexa\PluginCore\Fields\FieldGroups;
use Hexa\PluginCore\Library\Import\ImportDestination;
use Hexa\PluginCore\Library\Import\ImportEngine;
use Hexa\PluginCore\Library\Import\ImportStorage;
use Hexa\PluginCore\Library\Import\SourceAdapter;
use Hexa\PluginCore\Library\Import\SourceItem;
use RuntimeException;
use WP_Error;

/** Runs the test and supplies mutable in-memory source items without an HTTP server. */
final class ImportEngineTest implements SourceAdapter {
    private const TYPE = 'hexa_test_import';
    private const FIELD = 'field_hexa_import_test_note';
    private const LOG = 'hexa_import_engine_test_log';
    private array $items = [];

    /** Holds the fixture identity stable while its records change. */
    public function __construct( private readonly string $namespace ) {}

    /** Provides a fresh namespace to avoid matching another test invocation. */
    public function source_namespace(): string {
        return $this->namespace;
    }

    /** Delivers the fixture version for the current import. */
    public function items(): iterable {
        return $this->items;
    }

    /** Exercises repeat, update, editorial overrides, trash and interrupted writes. */
    public function run(): void {
        $storage = new ImportStorage();
        $config = new ActivityLogConfig( [
            'storage' => ActivityLogConfig::STORAGE_PERMANENT,
            'storage_key' => self::LOG,
        ] );
        $engine = new ImportEngine( $storage, $config );
        $destination = new ImportDestination(
            $this->namespace,
            self::TYPE,
            'draft',
            static fn( SourceItem $item ): array => [
                'post' => [ 'post_title' => $item->data['title'] ],
                'fields' => [ self::FIELD => $item->data['note'] ],
            ]
        );
        $key = $storage->identity_key( $destination->key, $this->source_namespace() );

        register_post_type( self::TYPE, [ 'public' => false, 'supports' => [ 'title' ] ] );
        FieldGroups::add( [
            'key' => 'group_hexa_import_test',
            'title' => 'Importer test',
            'fields' => [ [ 'key' => self::FIELD, 'name' => 'hexa_import_test_note', 'label' => 'Test note', 'type' => 'text' ] ],
        ] );

        $linked = 0;
        $known_ids = [ 'a', 'b', 'existing', 'second', 'atomic' ];
        try {
            $this->items = [ $this->item( 'a', 'Original', 'First note' ) ];
            $this->check( 1 === ( $engine->run( $this, $destination )['created'] ?? 0 ), 'first import creates one draft' );
            $id = $this->find( $storage, $key, 'a' );
            $this->check( $id > 0 && 'draft' === get_post_status( $id ), 'created post has an exact binding and selected status' );
            $this->check( 1 === ( $engine->run( $this, $destination )['unchanged'] ?? 0 )
                && $id === $this->find( $storage, $key, 'a' ), 'repeat keeps the post ID and creates no duplicate' );

            $this->items = [ $this->item( 'a', 'Source revised', 'Revised note' ) ];
            $this->check( 1 === ( $engine->run( $this, $destination )['updated'] ?? 0 )
                && 'Source revised' === get_post( $id )->post_title
                && 'Revised note' === Field::get( self::FIELD, $id ), 'changed source updates the same post and Core field' );

            wp_update_post( [ 'ID' => $id, 'post_title' => 'Editor title' ] );
            Field::update( self::FIELD, '', $id );
            $this->items = [ $this->item( 'a', 'Source after edit', 'Source after clear' ) ];
            $engine->run( $this, $destination );
            $this->check( 'Editor title' === get_post( $id )->post_title, 'hand-edited title is retained' );
            $this->check( '' === Field::get( self::FIELD, $id ), 'deliberately cleared field stays empty' );

            wp_trash_post( $id );
            $result = $engine->run( $this, $destination );
            $this->check( 0 === ( $result['created'] ?? -1 ) && 'post_trashed' === ( $result['issues'][0]['reason'] ?? '' )
                && $id === $this->find( $storage, $key, 'a' ), 'trashed item is logged and never recreated' );

            $this->items = [ $this->item( 'b', 'Before interruption', 'Initial note' ) ];
            $engine->run( $this, $destination );
            $second = $this->find( $storage, $key, 'b' );
            $this->items = [ $this->item( 'b', 'After interruption', 'Initial note' ) ];
            $state_key = str_replace( '_identity_', '_state_', $key );
            $interrupt = static function ( mixed $check, int $id, string $meta_key, mixed $value ) use ( $state_key, $second ): mixed {
                // The post write succeeds, then saving the cleared journal fails once.
                if ( $second === $id && $state_key === $meta_key && is_array( $value ) && ! isset( $value['pending'] ) ) {
                    return false;
                }
                return $check;
            };
            add_filter( 'update_post_metadata', $interrupt, 10, 4 );
            try {
                $result = $engine->run( $this, $destination );
            } finally {
                remove_filter( 'update_post_metadata', $interrupt, 10 );
            }
            $this->check( 'record_write_failed' === ( $result['issues'][0]['reason'] ?? '' )
                && 'b' === ( $result['issues'][0]['id'] ?? '' ), 'interruption is logged with the permanent item ID' );
            $this->items = [ $this->item( 'b', 'After recovery', 'Follow-up' ) ];
            $engine->run( $this, $destination );
            $this->check( $second === $this->find( $storage, $key, 'b' )
                && 'After recovery' === get_post( $second )->post_title, 'a retry recovers the journal and updates without duplication' );

            $this->items = [ $this->item( '', 'No GUID', '' ) ];
            $result = $engine->run( $this, $destination );
            $latest = array_reverse( ( new ActivityLogger( $config ) )->all() )[0];
            $this->check( 'missing_permanent_id' === ( $result['issues'][0]['reason'] ?? '' )
                && 1 === ( $latest->context['issues'][0]['position'] ?? 0 ), 'missing identifiers appear in the persistent run log' );

            $linked = (int) wp_insert_post( [ 'post_type' => self::TYPE, 'post_status' => 'draft', 'post_title' => 'Existing editorial post' ] );
            $guid = get_post( $linked )->guid;
            $this->check( true === $engine->bind_existing( $destination, $this->namespace, 'existing', $linked )
                && $guid === get_post( $linked )->guid && $linked === $this->find( $storage, $key, 'existing' ), 'association preserves the existing post and GUID' );
            $this->check( is_wp_error( $engine->bind_existing( $destination, $this->namespace, 'second', $linked ) )
                && is_wp_error( $engine->bind_existing( $destination, $this->namespace, 'existing', $second ) ),
                'association refuses both conflicting identities' );

            $deny = static function ( mixed $check, int $id, string $meta_key ) use ( $key ): mixed {
                // A failed identity insert must roll back the draft in the same transaction.
                return $key === $meta_key ? false : $check;
            };
            add_filter( 'add_post_metadata', $deny, 10, 3 );
            $this->items = [ $this->item( 'atomic', 'Rolled-back import', '' ) ];
            try {
                $result = $engine->run( $this, $destination );
            } finally {
                remove_filter( 'add_post_metadata', $deny, 10 );
            }
            $this->check( 1 === ( $result['failed'] ?? 0 ) && 0 === $this->find( $storage, $key, 'atomic' )
                && [] === get_posts( [ 'post_type' => self::TYPE, 'post_status' => 'draft', 'title' => 'Rolled-back import' ] ),
                'a failed identity write rolls back the draft' );
        } finally {
            foreach ( $known_ids as $identity ) {
                $id = $this->find( $storage, $key, $identity );
                if ( $id ) {
                    wp_delete_post( $id, true );
                }
            }
            if ( $linked && get_post( $linked ) ) {
                wp_delete_post( $linked, true );
            }
            ( new ActivityLogger( $config ) )->clear();
        }
    }

    /** Reads a fixture by the same identity path being exercised by the engine. */
    private function find( ImportStorage $storage, string $key, string $id ): int {
        $identity = $storage->identity_value( $id );
        return $storage->find_posts( self::TYPE, $key, [ $identity ] )[ $identity ] ?? 0;
    }

    /** Makes a mutable test item without changing its permanent ID. */
    private function item( string $id, string $title, string $note ): SourceItem {
        return new SourceItem( $id, [ 'title' => $title, 'note' => $note ] );
    }

    /** Stops the test at the earliest mismatched result and identifies the case. */
    private function check( bool $passed, string $description ): void {
        if ( ! $passed ) {
            throw new RuntimeException( 'FAIL: ' . $description );
        }
        echo 'PASS: ' . $description . "\n";
    }
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    throw new RuntimeException( 'Run this check through WP-CLI on a test site.' );
}
( new ImportEngineTest( wp_generate_uuid4() ) )->run();
