<?php

namespace Elementor {
    /** Provides editor state and the displayed shortcode setting for the hook test. */
    final class Widget_Base {
        /** Sets the shortcode setting and Elementor widget name. */
        public function __construct( private string $shortcode, private string $name = 'shortcode' ) {}
        /** Returns the registered Elementor widget name. */
        public function get_name(): string { return $this->name; }
        /** Returns the shortcode after Elementor settings resolution. */
        public function get_settings_for_display( string $key ): string { return $this->shortcode; }
    }

    /** Provides the edit and preview objects used by the filter. */
    final class Plugin {
        public static $instance;
    }
}

namespace {
    use Elementor\Plugin;
    use Elementor\Widget_Base;
    use Hexa\PluginCore\ShortcodeRegistry\ElementorShortcodeVisibility;

    /** Records the hooks so testing exercises the same functions Elementor invokes. */
    function add_filter( string $hook, callable $callback, int $priority, int $args ): void {
        $GLOBALS['filters'][ $hook ][] = $callback;
    }

    /** Provides the request's WordPress admin state. */
    function is_admin(): bool { return $GLOBALS['admin']; }

    /** Models WordPress tag matching with the escape captures used by the Core helper. */
    function get_shortcode_regex( array $tags ): string {
        return '\[(\[?)(' . implode( '|', array_map( 'preg_quote', $tags ) ) . ')([^\]]*)()()\](\]?)';
    }

    /** Fails on the first unexpected hook result. */
    function check( bool $condition, string $case ): void {
        if ( ! $condition ) {
            fwrite( STDERR, "FAIL: $case\n" );
            exit( 1 );
        }
    }

    /** Controls Elementor's edit and preview states independently. */
    final class ElementorMode {
        public bool $active = false;
        /** Reports whether Elementor is editing. */
        public function is_edit_mode(): bool { return $this->active; }
        /** Reports whether Elementor is previewing. */
        public function is_preview_mode(): bool { return $this->active; }
    }

    require dirname( __DIR__ ) . '/src/ShortcodeRegistry/ElementorShortcodeVisibility.php';

    $GLOBALS['filters'] = [];
    $GLOBALS['admin'] = false;
    $editor = new ElementorMode();
    $preview = new ElementorMode();
    Plugin::$instance = (object) [ 'editor' => $editor, 'preview' => $preview ];

    ElementorShortcodeVisibility::omit_empty_widgets_for( [ 'quiet' ] );
    ElementorShortcodeVisibility::omit_empty_widgets_for( [ 'silent' ] );
    check( count( $filters['elementor/widget/render_content'] ) === 1, 'The render hook is installed once for both plugins.' );
    check( count( $filters['elementor/frontend/widget/should_render'] ) === 1, 'The wrapper hook is installed once.' );

    $observe = $filters['elementor/widget/render_content'][0];
    $render = $filters['elementor/frontend/widget/should_render'][0];
    $empty = '<div class="elementor-shortcode">  </div>';

    foreach ( [ '[quiet post_id="29"]', '[silent]' ] as $shortcode ) {
        $widget = new Widget_Base( $shortcode );
        check( $empty === $observe( $empty, $widget ), 'The observation leaves the rendered content alone.' );
        check( ! $render( true, $widget ), 'A standalone, opted-in empty shortcode loses its wrapper.' );
        check( $render( true, $widget ), 'A render decision is consumed and does not spill into a later render.' );
    }

    $widget = new Widget_Base( '[quiet]' );
    $observe( $empty, $widget );
    $observe( '<div class="elementor-shortcode"><audio controls></audio></div>', $widget );
    check( $render( true, $widget ), 'Rendered audio is kept even without text.' );

    foreach ( [ 'Before [quiet]', '[quiet] [silent]', '[elsewhere]', '[[quiet]]' ] as $shortcode ) {
        $widget = new Widget_Base( $shortcode );
        $observe( $empty, $widget );
        check( $render( true, $widget ), 'Mixed, escaped, and unregistered shortcodes are kept.' );
    }

    $widget = new Widget_Base( '[quiet]', 'table-of-contents' );
    $observe( $empty, $widget );
    check( $render( true, $widget ), 'Elementor native widgets keep their existing policy.' );

    $widget = new Widget_Base( '[quiet]' );
    foreach ( [ $editor, $preview ] as $mode ) {
        $mode->active = true;
        $observe( $empty, $widget );
        check( $render( true, $widget ), 'Editor and preview wrappers remain available.' );
        $mode->active = false;
    }

    check( ! $render( false, $widget ), 'Existing Elementor visibility decisions are preserved.' );
    echo "PASS: shared empty shortcode widget visibility behavior\n";
}
