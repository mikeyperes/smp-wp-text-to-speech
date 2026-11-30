<?php

namespace Hexa\PluginCore\ShortcodeRegistry;

use Elementor\Plugin;
use Elementor\Widget_Base;
use SplObjectStorage;

/** Removes empty Elementor wrappers for shortcode tags their owners opt in. */
final class ElementorShortcodeVisibility {
    /** @var array<string,true> Shortcodes whose owners opt in to empty-widget removal. */
    private static array $tags = [];

    /** Stores widget instances until Elementor decides whether to print their outer wrappers. */
    private static ?SplObjectStorage $empty_widgets = null;

    /** Registers owned shortcode tags and installs the shared hooks once. */
    public static function omit_empty_widgets_for( array $shortcode_tags ): void {
        if ( [] === $shortcode_tags ) {
            return;
        }

        foreach ( $shortcode_tags as $tag ) {
            self::$tags[ $tag ] = true;
        }

        if ( null !== self::$empty_widgets ) {
            return;
        }

        self::$empty_widgets = new SplObjectStorage();
        add_filter( 'elementor/widget/render_content', [ self::class, 'observe_output' ], PHP_INT_MAX, 2 );
        add_filter( 'elementor/frontend/widget/should_render', [ self::class, 'should_render' ], PHP_INT_MAX, 2 );
    }

    /**
     * Summary: Detects empty output from a standalone, opted-in shortcode widget.
     * Issue: Elementor still prints the widget wrapper when its shortcode returns an empty string.
     * Solution: Read Elementor's already-rendered content so the shortcode runs only once and mixed content is preserved.
     * Test: tests/elementor-shortcode-visibility.php.
     */
    public static function observe_output( string $content, Widget_Base $widget ): string {
        if ( 'shortcode' !== $widget->get_name() ) {
            return $content;
        }

        self::$empty_widgets->detach( $widget );
        if ( ! preg_match( '/\A<div class="elementor-shortcode">\s*<\/div>\z/', trim( $content ) )
            || is_admin()
            || Plugin::$instance->editor->is_edit_mode()
            || Plugin::$instance->preview->is_preview_mode()
        ) {
            return $content;
        }

        $shortcode = trim( (string) $widget->get_settings_for_display( 'shortcode' ) );
        $pattern = get_shortcode_regex( array_keys( self::$tags ) );
        if ( preg_match( '/\A' . $pattern . '\z/s', $shortcode, $matches ) && '' === $matches[1] && '' === $matches[6] ) {
            self::$empty_widgets->attach( $widget );
        }

        return $content;
    }

    /** Consumes the recorded result and keeps any other filter's decision to hide the widget. */
    public static function should_render( bool $should_render, Widget_Base $widget ): bool {
        $empty = self::$empty_widgets->contains( $widget );
        self::$empty_widgets->detach( $widget );

        return $should_render && ! $empty;
    }
}
