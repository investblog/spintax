<?php
/**
 * Rendering context — variable scopes and circular-reference protection.
 *
 * @package Spintax
 */

namespace Spintax\Core\Render;

use Spintax\Core\Engine\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable context object passed through the rendering pipeline.
 *
 * Variable precedence: runtime > local > global.
 */
class RenderContext {

	/**
	 * Site-wide variables defined in plugin settings.
	 *
	 * @var array<string, string>
	 */
	private array $global_vars;

	/**
	 * Variables defined inside the template: raw `#set` values, plus `#def` values already frozen
	 * by the roll stage. Both land in the same layer — the difference between them is settled
	 * before they get here.
	 *
	 * @var array<string, string>
	 */
	private array $local_vars;

	/**
	 * Variables passed at render time via shortcode attributes or PHP call.
	 *
	 * @var array<string, string>
	 */
	private array $runtime_vars;

	/**
	 * Template IDs currently being rendered for circular-reference detection.
	 *
	 * @var int[]
	 */
	private array $call_stack;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $global_vars  Site-wide variables.
	 * @param array<string, string> $local_vars   From #set directives.
	 * @param array<string, string> $runtime_vars From shortcode/PHP call.
	 * @param int[]                 $call_stack   Template IDs already in the render chain.
	 */
	public function __construct(
		array $global_vars = array(),
		array $local_vars = array(),
		array $runtime_vars = array(),
		array $call_stack = array()
	) {
		$this->global_vars  = self::normalize_keys( $global_vars );
		$this->local_vars   = self::normalize_keys( $local_vars );
		// Runtime values are data, so the span range comes out of them wherever they enter: a value
		// cannot carry a ready-made `/! … !/` token past the template's own sanitising (spintax-js
		// ADR 0001 rule 4). `with_runtime()` strips what it adds the same way; derived contexts are
		// copies of an admitted one, and only `with_template_runtime()` admits a token on purpose.
		$this->runtime_vars = array_map( array( Parser::class, 'strip_span_range' ), self::normalize_keys( $runtime_vars ) );
		$this->call_stack   = $call_stack;
	}

	/**
	 * Get all variables merged with correct precedence: runtime > local > global.
	 *
	 * @return array<string, string>
	 */
	public function get_merged_variables(): array {
		return array_replace( $this->global_vars, $this->local_vars, $this->runtime_vars );
	}

	/**
	 * Deterministic hash of runtime variables — used as part of the cache key.
	 */
	public function get_context_hash(): string {
		if ( empty( $this->runtime_vars ) ) {
			return 'default';
		}

		$sorted = $this->runtime_vars;
		ksort( $sorted );
		return md5( wp_json_encode( $sorted ) );
	}

	/**
	 * Return a new context with additional local variables (from #set).
	 *
	 * @param array<string, string> $local_vars Parsed #set definitions.
	 * @return self
	 */
	public function with_local( array $local_vars ): self {
		// Derived contexts are copies: the runtime values in $this were admitted already, and
		// re-running the constructor would strip a span a template passed on deliberately.
		$derived             = clone $this;
		$derived->local_vars = array_replace( $this->local_vars, self::normalize_keys( $local_vars ) );
		return $derived;
	}

	/**
	 * Return a new context with additional/overridden runtime variables.
	 *
	 * The values are data, so the span range is stripped from them on the way in.
	 *
	 * @param array<string, string> $vars Extra runtime variables.
	 * @return self
	 */
	public function with_runtime( array $vars ): self {
		$derived               = clone $this;
		$derived->runtime_vars = array_replace(
			$this->runtime_vars,
			array_map( array( Parser::class, 'strip_span_range' ), self::normalize_keys( $vars ) )
		);
		return $derived;
	}

	/**
	 * Return a new context with runtime variables a TEMPLATE passes on: the attributes of a
	 * `[spintax]` shortcode written in a template body, read from its projected source.
	 *
	 * Unlike {@see with_runtime()} these keep the span range. Their text is author markup that
	 * already went through the projection (comments removed, spans encoded, the range stripped
	 * everywhere else), so a token in it is a span the author wrote — stripping it would delete
	 * the span's content, and decoding it would hand the child spintax to spin. Kept, it rides
	 * into the child's `%var%` as a token and is decoded once, at the end of the outermost render.
	 *
	 * @param array<string, string> $vars Attribute values from a template's own source.
	 * @return self
	 */
	public function with_template_runtime( array $vars ): self {
		$derived               = clone $this;
		$derived->runtime_vars = array_replace( $this->runtime_vars, self::normalize_keys( $vars ) );
		return $derived;
	}

	/**
	 * Return a clean context for nested template rendering.
	 *
	 * Nested templates inherit global and runtime variables but NOT
	 * the parent's local (#set) variables — they define their own.
	 * The call stack is preserved for circular reference detection.
	 *
	 * @return self
	 */
	public function for_child_render(): self {
		$derived             = clone $this;
		$derived->local_vars = array(); // Child has its own #set scope.
		return $derived;
	}

	/**
	 * Return a new context with a template ID pushed onto the call stack.
	 *
	 * @param int $template_id Template post ID.
	 * @return self
	 */
	public function push_template( int $template_id ): self {
		$derived             = clone $this;
		$derived->call_stack = array_merge( $this->call_stack, array( $template_id ) );
		return $derived;
	}

	/**
	 * Check if a template is already in the render chain (circular reference).
	 *
	 * @param int $template_id Template post ID to check.
	 * @return bool True if template is already being rendered.
	 */
	public function has_template( int $template_id ): bool {
		return in_array( $template_id, $this->call_stack, true );
	}

	/**
	 * Get the current call stack.
	 *
	 * @return int[]
	 */
	public function get_call_stack(): array {
		return $this->call_stack;
	}

	/**
	 * Normalise variable keys to lowercase.
	 *
	 * @param array<string, string> $vars Variable name-value pairs to normalise.
	 * @return array<string, string>
	 */
	private static function normalize_keys( array $vars ): array {
		$out = array();
		foreach ( $vars as $k => $v ) {
			$out[ strtolower( (string) $k ) ] = (string) $v;
		}
		return $out;
	}
}
