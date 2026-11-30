<?php
/** Reads and writes the registered post and field values of an imported record. */

namespace Hexa\PluginCore\Library\Import;

use Hexa\PluginCore\Fields\Field;
use Hexa\PluginCore\Fields\FieldGroups;
use RuntimeException;

/** Preserves editorial changes while applying new values from the owning source. */
final class ImportRecords {
    private const TEXT_FIELDS = [ 'post_title', 'post_content', 'post_excerpt' ];

    /** Shares the durable field ownership state with the importer. */
    public function __construct( private readonly ImportStorage $storage ) {}

    /** Inserts, updates or leaves alone an exactly matched record. */
    public function apply( ImportDestination $target, SourceItem $item, string $binding_key, string $identity, int $id ): string {
        $mapping = ( $target->map )( $item );
        $post_values = $this->post_values( $mapping['post'] ?? [] );
        $fields = $this->registered_fields( $mapping['fields'] ?? [] );
        $created = 0 === $id;

        if ( $created ) {
            // Keep incomplete records off the public site until all fields are saved.
            $id = $this->storage->insert_draft(
                $this->post_dates( $post_values ) + [
                    'post_status' => 'draft',
                    'post_type' => $target->post_type,
                    'meta_input' => $target->initial_meta,
                ],
                $binding_key,
                $identity
            );
        }

        $post = get_post( $id );
        if ( ! $post ) {
            throw new RuntimeException( 'The import record is unavailable.' );
        }

        $state = $this->storage->state( $id, $binding_key );
        $first_run = ! $state['ready'];
        $this->recover_pending( $id, $post, $state );
        $changes = [];
        foreach ( $post_values as $key => $value ) {
            $current = $this->post_value( $post, $key );
            if ( $created || ( $first_run && ! array_key_exists( $key, $state['values'] ) && $current === $value ) ) {
                $state['values'][ $key ] = $current;
                continue;
            }
            if ( $this->may_write( $state, $key, $current, false ) ) {
                $state['values'][ $key ] = $current;
                if ( $current !== $value ) {
                    $changes[ $key ] = $value;
                }
            }
        }

        if ( [] !== $changes ) {
            $state['pending'] = $changes;
            $this->storage->save( $id, $binding_key, $state );
            $this->post_write( [ 'ID' => $id ] + $changes );
            $post = get_post( $id );
            foreach ( array_keys( $changes ) as $key ) {
                $state['values'][ $key ] = $this->post_value( $post, $key );
            }
            unset( $state['pending'] );
        }

        $changed = [] !== $changes;
        foreach ( $fields as $key => $value ) {
            $field = FieldGroups::get_field( $key );
            $current = Field::get( $key, $id, false );
            $stored = metadata_exists( 'post', $id, $field['name'] );
            if ( ! $this->may_write( $state, $key, $current, $stored ) ) {
                continue;
            }
            if ( ! $this->same( $current, $value ) ) {
                $state['values'][ $key ] = $current;
                $state['pending'] = [ $key => $value ];
                $this->storage->save( $id, $binding_key, $state );
                if ( ! Field::update( $key, $value, $id ) && ! $this->same( Field::get( $key, $id, false ), $value ) ) {
                    throw new RuntimeException( 'An import field could not be written.' );
                }
                unset( $state['pending'] );
                $changed = true;
            }
            $state['values'][ $key ] = Field::get( $key, $id, false );
        }

        if ( ! $state['ready'] && 'publish' === $target->new_status && 'draft' === $post->post_status ) {
            $this->post_write( [
                'ID' => $id,
                'post_status' => 'publish',
                'post_date' => $post->post_date,
                'post_date_gmt' => $post->post_date_gmt,
                'edit_date' => true,
            ] );
        }
        $state['ready'] = true;
        $this->storage->save( $id, $binding_key, $state );

        return $first_run ? 'created' : ( $changed ? 'updated' : 'unchanged' );
    }

    /** Recovers a completed write after an interrupted run without claiming an editorial edit. */
    private function recover_pending( int $id, object $post, array &$state ): void {
        foreach ( $state['pending'] ?? [] as $key => $wanted ) {
            $current = str_starts_with( $key, 'field_' )
                ? Field::get( $key, $id, false )
                : $this->post_value( $post, $key );
            if ( $this->same( $current, $wanted ) ) {
                $state['values'][ $key ] = $current;
            }
        }
        unset( $state['pending'] );
    }

    /** Uses only supported WordPress fields and strips untrusted source markup. */
    private function post_values( array $values ): array {
        $safe = [];
        foreach ( self::TEXT_FIELDS as $key ) {
            if ( isset( $values[ $key ] ) ) {
                $safe[ $key ] = 'post_title' === $key
                    ? sanitize_text_field( $values[ $key ] )
                    : wp_kses_post( $values[ $key ] );
            }
        }
        if ( ! empty( $values['post_date_gmt'] ) ) {
            $safe['post_date_gmt'] = $values['post_date_gmt'];
        }
        return $safe;
    }

    /** Accepts only registered Core field keys so writes respect the destination's field definitions. */
    private function registered_fields( array $values ): array {
        foreach ( $values as $key => $value ) {
            if ( ! is_string( $key ) || ! str_starts_with( $key, 'field_' ) || null === FieldGroups::get_field( $key ) ) {
                throw new RuntimeException( 'The import mapping refers to an unregistered field.' );
            }
        }
        return $values;
    }

    /** Supplies a stable UTC date even while WordPress represents a draft with an empty GMT date. */
    private function post_value( object $post, string $key ): string {
        if ( 'post_date_gmt' === $key && '0000-00-00 00:00:00' === $post->post_date_gmt ) {
            return get_gmt_from_date( $post->post_date );
        }
        return (string) $post->$key;
    }

    /** Permanently cedes a changed value to the editor, including a deliberately cleared value. */
    private function may_write( array &$state, string $key, mixed $current, bool $stored ): bool {
        if ( isset( $state['edited'][ $key ] ) ) {
            return false;
        }
        if ( array_key_exists( $key, $state['values'] ) ) {
            if ( $this->same( $current, $state['values'][ $key ] ) ) {
                return true;
            }
        } elseif ( ! $stored && in_array( $current, [ null, '', [], false ], true ) ) {
            return true;
        }
        $state['edited'][ $key ] = true;
        return false;
    }

    /** Compares scalar values the same way WordPress stores them in post meta. */
    private function same( mixed $current, mixed $wanted ): bool {
        return is_scalar( $current ) && is_scalar( $wanted )
            ? (string) $current === (string) $wanted
            : $current === $wanted;
    }

    /** Keeps local and UTC dates paired when WordPress saves a supplied date. */
    private function post_dates( array $data ): array {
        if ( ! empty( $data['post_date_gmt'] ) && '0000-00-00 00:00:00' !== $data['post_date_gmt'] ) {
            $data['post_date'] = get_date_from_gmt( $data['post_date_gmt'] );
            $data['edit_date'] = true;
        }

        return $data;
    }

    /** Updates an existing post through WordPress so normal save hooks run. */
    private function post_write( array $data ): int {
        $id = wp_update_post( wp_slash( $this->post_dates( $data ) ), true );
        if ( is_wp_error( $id ) || ! $id ) {
            throw new RuntimeException( 'WordPress rejected the imported record.' );
        }
        return (int) $id;
    }
}
