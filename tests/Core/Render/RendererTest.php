<?php

namespace Spintax\Tests\Core\Render;

use Spintax\Core\Engine\Parser;
use Spintax\Core\PostType\TemplatePostType;
use Spintax\Core\Render\Renderer;
use Spintax\Core\Settings\SettingsRepository;
use Spintax\Support\OptionKeys;

class RendererTest extends \WP_UnitTestCase {

	private Renderer $renderer;

	public function set_up(): void {
		parent::set_up();
		// Use deterministic parser for predictable output.
		$parser         = new Parser( static fn( int $min, int $max ): int => $min );
		$this->renderer = new Renderer( $parser );
		delete_option( OptionKeys::SETTINGS );
		delete_option( OptionKeys::GLOBAL_VARIABLES );
		wp_cache_flush();
	}

	/**
	 * Helper: create a published template and return its ID.
	 */
	private function make_template( string $title, string $content, string $status = 'publish' ): int {
		return wp_insert_post( array(
			'post_type'    => TemplatePostType::POST_TYPE,
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => $status,
		) );
	}

	/**
	 * Create a parser with a predefined RNG sequence.
	 *
	 * The last value is reused when the sequence is exhausted.
	 *
	 * @param int[] $sequence RNG values to return in order.
	 * @param int   $calls    Receives the number of RNG invocations.
	 */
	private function make_sequence_parser( array $sequence, int &$calls ): Parser {
		$index = 0;
		$calls = 0;

		return new Parser(
			static function ( int $min, int $max ) use ( $sequence, &$index, &$calls ): int {
				++$calls;

				$last_index = count( $sequence ) - 1;
				$value      = $sequence[ min( $index, $last_index ) ] ?? $min;
				++$index;

				return max( $min, min( $max, $value ) );
			}
		);
	}

	// =========================================================================
	// Basic rendering
	// =========================================================================

	public function test_render_by_id(): void {
		$id     = $this->make_template( 'Test', '{Hello|Hi} World' );
		$result = $this->renderer->render( $id );
		$this->assertSame( 'Hello World', $result );
	}

	public function test_render_by_slug(): void {
		$this->make_template( 'My Template', 'Content here' );
		$result = $this->renderer->render( 'my-template' );
		$this->assertSame( 'Content here', $result );
	}

	public function test_render_nonexistent_returns_empty(): void {
		$this->assertSame( '', $this->renderer->render( 99999 ) );
		$this->assertSame( '', $this->renderer->render( 'no-such-slug' ) );
	}

	public function test_render_empty_template(): void {
		$id = $this->make_template( 'Empty', '' );
		$this->assertSame( '', $this->renderer->render( $id ) );
	}

	// =========================================================================
	// Variables
	// =========================================================================

	public function test_local_variables(): void {
		$id     = $this->make_template( 'Vars', "#set %name% = World\nHello %name%!" );
		$result = $this->renderer->render( $id );
		$this->assertSame( 'Hello World!', $result );
	}

	public function test_runtime_variables(): void {
		$id     = $this->make_template( 'Runtime', 'Hello %name%!' );
		$result = $this->renderer->render( $id, array( 'name' => 'Alice' ) );
		$this->assertSame( 'Hello Alice!', $result );
	}

	public function test_global_variables(): void {
		update_option( OptionKeys::GLOBAL_VARIABLES, array( 'site' => 'MySite' ) );
		$id     = $this->make_template( 'Global', 'Welcome to %site%' );
		$result = $this->renderer->render( $id );
		$this->assertSame( 'Welcome to MySite', $result );
	}

	public function test_variable_precedence(): void {
		update_option( OptionKeys::GLOBAL_VARIABLES, array( 'x' => 'global' ) );
		$id     = $this->make_template( 'Prec', "#set %x% = local\n%x%" );
		$result = $this->renderer->render( $id );
		$this->assertSame( 'Local', $result ); // local overrides global, capitalised by post-process.
	}

	public function test_runtime_overrides_local(): void {
		$id     = $this->make_template( 'Override', "#set %x% = local\n%x%" );
		$result = $this->renderer->render( $id, array( 'x' => 'runtime' ) );
		$this->assertSame( 'Runtime', $result );
	}

	public function test_default_context_cache_reuses_first_randomised_output(): void {
		$calls    = 0;
		$parser   = $this->make_sequence_parser( array( 0, 1 ), $calls );
		$renderer = new Renderer( $parser );
		$id       = $this->make_template( 'Cached Random', "#set %greeting% = {hello|hi}\n%greeting%" );

		$first  = $renderer->render( $id );
		$second = $renderer->render( $id );

		$this->assertSame( 'Hello', $first );
		$this->assertSame( $first, $second );
		$this->assertSame( 1, $calls );
	}

	public function test_ttl_zero_rerenders_randomised_output_on_each_request(): void {
		$calls    = 0;
		$parser   = $this->make_sequence_parser( array( 0, 1 ), $calls );
		$renderer = new Renderer( $parser );
		$id       = $this->make_template( 'Uncached Random', "#set %greeting% = {hello|hi}\n%greeting%" );

		update_post_meta( $id, OptionKeys::META_CACHE_TTL, 0 );

		$first  = $renderer->render( $id );
		$second = $renderer->render( $id );

		$this->assertSame( 'Hello', $first );
		$this->assertSame( 'Hi', $second );
		$this->assertSame( 2, $calls );
	}

	public function test_process_template_rerandomises_on_each_generation_call(): void {
		$calls    = 0;
		$parser   = $this->make_sequence_parser( array( 0, 1 ), $calls );
		$renderer = new Renderer( $parser );
		$template = "#set %greeting% = {hello|hi}\n%greeting%";

		$first  = $renderer->process_template( $template );
		$second = $renderer->process_template( $template );

		$this->assertSame( 'Hello', $first );
		$this->assertSame( 'Hi', $second );
		$this->assertSame( 2, $calls );
	}

	// =========================================================================
	// Verbatim spans (spintax-js#92)
	// =========================================================================

	public function test_verbatim_span_is_kept_and_still_sanitised(): void {
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->process_template( 'see /!{a|b} <script>x</script>!/ ok' );

		// Kept as written, but the content reaches Stage 11 like any other text.
		$this->assertSame( 'See {a|b} x ok', $result );
	}

	public function test_verbatim_span_in_an_include_is_decoded_once_and_cached_encoded(): void {
		$child    = $this->make_template( 'verbatim-child', '/!a ,b!/' );
		$parent   = $this->make_template( 'Verbatim Parent', "See:\n#include \"verbatim-child\"" );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		// The parent's post-process does not reach into the body's span ("a, b").
		$this->assertSame( "See:\na ,b", $renderer->render( $parent ) );
		// The body was cached while nested; served alone it is still decoded.
		$this->assertSame( 'a ,b', $renderer->render( $child ) );
		$this->assertSame( "See:\na ,b", $renderer->render( $parent ) );
	}

	public function test_a_large_verbatim_span_decodes_and_leaves_the_others_decodable(): void {
		// The token pattern once repeated a group, and PCRE spent stack per repetition: from about
		// 24,500 characters of content the decode failed and EVERY span stayed encoded, small ones
		// included (spintax/core 0.14.2).
		$big      = str_repeat( 'z', 100000 );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		$this->assertSame( "Small {keep} and big {$big} end.", $renderer->process_template( "small /!{keep}!/ and big /!{$big}!/ end." ) );
	}

	public function test_verbatim_span_in_a_nested_shortcode_attribute_is_passed_literally(): void {
		$this->make_template( 'verbatim-attr-child', 'Hello %foo%.' );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		// Was stripped whole as a token in a runtime value: "Hello.". The template's own attribute
		// now carries its span into the child, unspun and untouched by the post-process.
		$parent = $this->make_template( 'Verbatim Attr Parent', '[spintax slug="verbatim-attr-child" foo="/!{x|y} ,z!/"]' );
		$this->assertSame( 'Hello {x|y} ,z.', $renderer->render( $parent ) );

		// The slug is a name: a span around it is decoded and the child is found.
		$by_span = $this->make_template( 'Verbatim Slug Parent', '[spintax slug="/!verbatim-attr-child!/" foo="z"]' );
		$this->assertSame( 'Hello z.', $renderer->render( $by_span ) );

		// Data still cannot carry a token: the same attribute in POST content is a runtime value.
		$token = Parser::encode_verbatim( '<b>forged</b>' );
		$this->assertSame( 'Hello ab.', do_shortcode( '[spintax slug="verbatim-attr-child" foo="a' . $token . 'b"]' ) );
	}

	public function test_verbatim_span_in_a_global_variable_renders_as_a_template_set_would(): void {
		$token = Parser::encode_verbatim( '<b>forged</b>' );
		update_option( OptionKeys::GLOBAL_VARIABLES, array( 'cta' => '/!{Buy|Get}!/', 'forged' => "pre{$token}post" ) );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		// Projected like a template's own #set: the span is kept as written...
		$this->assertSame( 'Click {Buy|Get} now.', $renderer->process_template( 'Click %cta% now.' ) );
		// ...and a ready-made token typed into a global is stripped, not decoded.
		$this->assertSame( 'Value: prepost.', $renderer->process_template( 'Value: %forged%.' ) );
	}

	// =========================================================================
	// Nested templates
	// =========================================================================

	public function test_nested_via_include(): void {
		$this->make_template( 'child-tpl', 'Child content' );
		// #include must be on its own line (spec: start of logical line).
		$parent = $this->make_template( 'Parent', "Before.\n#include \"child-tpl\"" );

		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->render( $parent );
		$this->assertStringContainsString( 'Child content', $result );
		$this->assertStringContainsString( 'Before.', $result );
	}

	public function test_nested_via_shortcode(): void {
		$child_id = $this->make_template( 'inner', 'Inner text' );
		$parent   = $this->make_template( 'Outer', 'Start [spintax slug="inner"] end' );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->render( $parent );
		$this->assertStringContainsString( 'Inner text', $result );
		$this->assertStringContainsString( 'Start', $result );
	}

	public function test_circular_reference_returns_empty(): void {
		$id_a = $this->make_template( 'tpl-a', '#include "tpl-b"' );
		$id_b = $this->make_template( 'tpl-b', '#include "tpl-a"' );

		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->render( $id_a );
		// Should not infinite-loop, should return something without crashing.
		$this->assertIsString( $result );
	}

	public function test_nested_with_runtime_vars(): void {
		$child  = $this->make_template( 'greet', 'Hello %name%!' );
		$parent = $this->make_template( 'Wrap', '[spintax slug="greet" name="Bob"]' );

		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->render( $parent );
		$this->assertStringContainsString( 'Hello Bob!', $result );
	}

	/**
	 * Regression: child templates must NOT inherit parent's #set local variables.
	 * Only global and runtime vars are passed; child defines its own locals.
	 */
	public function test_child_does_not_inherit_parent_set_vars(): void {
		$this->make_template( 'child-scope', 'Child sees %x%' );
		$parent = $this->make_template( 'Parent Scope', "#set %x% = parent\n#include \"child-scope\"" );

		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );
		$result   = $renderer->render( $parent );
		// %x% is NOT defined in child and NOT a global → should remain as literal %x%.
		$this->assertStringContainsString( '%x%', $result );
		$this->assertStringNotContainsString( 'parent', strtolower( $result ) );
	}

	/**
	 * Regression: force-fresh render bypasses child caches.
	 */
	public function test_render_fresh_bypasses_child_cache(): void {
		$child  = $this->make_template( 'cached-child', '{Alpha|Beta}' );
		$parent = $this->make_template( 'cached-parent', "#include \"cached-child\"" );

		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		// First render — populates caches.
		$first = $renderer->render( $parent );

		// render_fresh should bypass cache and produce a fresh render.
		$fresh = $renderer->render_fresh( $parent );

		// Both should contain valid output (not empty, not raw spintax).
		$this->assertNotEmpty( $first );
		$this->assertNotEmpty( $fresh );
		$this->assertStringNotContainsString( '{', $fresh );
	}

	// =========================================================================
	// Shortcode integration
	// =========================================================================

	public function test_shortcode_renders(): void {
		$id = $this->make_template( 'sc-test', '{Good|Nice} day' );

		// Register shortcode if not already.
		$sc = new \Spintax\Core\Shortcode\ShortcodeController(
			new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) )
		);
		$sc->init();

		$result = do_shortcode( '[spintax id="' . $id . '"]' );
		$this->assertSame( 'Good day', $result );
	}

	public function test_shortcode_with_slug(): void {
		$this->make_template( 'day-greeting', 'Have a {good|great} day' );
		$sc = new \Spintax\Core\Shortcode\ShortcodeController(
			new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) )
		);
		$sc->init();

		$result = do_shortcode( '[spintax slug="day-greeting"]' );
		$this->assertSame( 'Have a good day', $result );
	}

	public function test_shortcode_passes_runtime_vars(): void {
		$this->make_template( 'hello-tpl', 'Hello %who%!' );
		$sc = new \Spintax\Core\Shortcode\ShortcodeController(
			new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) )
		);
		$sc->init();

		$result = do_shortcode( '[spintax slug="hello-tpl" who="World"]' );
		$this->assertSame( 'Hello World!', $result );
	}

	// =========================================================================
	// PHP helper
	// =========================================================================

	public function test_spintax_render_function_exists(): void {
		$this->assertTrue( function_exists( 'spintax_render' ) );
	}

	public function test_spintax_render_by_slug(): void {
		$this->make_template( 'func-test', 'Function works' );
		$result = spintax_render( 'func-test' );
		$this->assertStringContainsString( 'Function works', $result );
	}

	/**
	 * Regression: the WooCommerce product-context wiring added to spintax_render()
	 * must not disturb the existing explicit-variable pass-through. (WooCommerce
	 * is absent in the test env, so the product source is a no-op here.)
	 */
	public function test_spintax_render_passes_explicit_vars_after_woo_wiring(): void {
		$this->make_template( 'Woo Helper Vars', 'Hello %who%!' );
		$result = spintax_render( 'woo-helper-vars', array( 'who' => 'World' ) );
		$this->assertSame( 'Hello World!', $result );
	}

	// =========================================================================
	// HTML sanitisation
	// =========================================================================

	public function test_output_is_sanitised(): void {
		$id     = $this->make_template( 'XSS', '<script>alert(1)</script><p>Safe</p>' );
		$result = $this->renderer->render( $id );
		$this->assertStringNotContainsString( '<script>', $result );
		$this->assertStringContainsString( '<p>Safe</p>', $result );
	}

	// =========================================================================
	// process_template (admin preview path)
	// =========================================================================

	public function test_process_template_without_post(): void {
		$result = $this->renderer->process_template(
			"#set %x% = World\n{Hello|Hi} %x%!",
			array()
		);
		$this->assertSame( 'Hello World!', $result );
	}

	// =========================================================================
	// `{?VAR?then|else}` conditionals (integration with full pipeline)
	// =========================================================================

	public function test_conditional_truthy_runtime_variable(): void {
		$result = $this->renderer->process_template(
			'{?HasBonus?Claim bonus|Deposit}',
			array( 'HasBonus' => '1' )
		);
		$this->assertSame( 'Claim bonus', $result );
	}

	public function test_conditional_falsy_runtime_variable(): void {
		$result = $this->renderer->process_template(
			'{?HasBonus?Claim bonus|Deposit}',
			array( 'HasBonus' => '' )
		);
		$this->assertSame( 'Deposit', $result );
	}

	public function test_conditional_undefined_falls_to_else(): void {
		$result = $this->renderer->process_template(
			'{?HasBonus?Claim bonus|Deposit}',
			array()
		);
		$this->assertSame( 'Deposit', $result );
	}

	/**
	 * §9.5 — conditional inside variable value resolves on pass 2.
	 */
	public function test_conditional_inside_variable_value_resolves_truthy(): void {
		$result = $this->renderer->process_template(
			"#set %CTA% = {?HasBonus?Claim bonus|Deposit}\n#set %HasBonus% = 1\n%CTA%",
			array()
		);
		$this->assertSame( 'Claim bonus', $result );
	}

	public function test_conditional_inside_variable_value_resolves_falsy(): void {
		$result = $this->renderer->process_template(
			"#set %CTA% = {?HasBonus?Claim bonus|Deposit}\n#set %HasBonus% =\n%CTA%",
			array()
		);
		$this->assertSame( 'Deposit', $result );
	}

	/**
	 * §9.6 — composition with permutations after the conditional pass.
	 */
	public function test_conditional_truthy_keeps_nested_permutation(): void {
		$result = $this->renderer->process_template(
			'{?A?[<sep=", ";minsize=3;maxsize=3>x|y|z]}',
			array( 'A' => '1' )
		);
		// Deterministic parser picks indexes deterministically, but
		// post_process upper-cases the first letter — compare case-
		// insensitive. Just assert all elements surface and no
		// `[`/`]` leaked from the permutation stage.
		$lowered = strtolower( $result );
		$this->assertStringContainsString( 'x', $lowered );
		$this->assertStringContainsString( 'y', $lowered );
		$this->assertStringContainsString( 'z', $lowered );
		$this->assertStringNotContainsString( '[', $result );
		$this->assertStringNotContainsString( ']', $result );
	}

	public function test_conditional_falsy_skips_permutation_entirely(): void {
		$result = $this->renderer->process_template(
			'{?A?[<sep=", ";minsize=3;maxsize=3>x|y|z]}',
			array( 'A' => '' )
		);
		$this->assertSame( '', $result );
	}

	/**
	 * §9.9 — known footgun: #set inside a conditional branch is extracted
	 * unconditionally before the conditional pass runs, so all branches'
	 * #sets are applied (last definition wins).
	 */
	public function test_set_inside_conditional_branch_extracted_unconditionally(): void {
		$result = $this->renderer->process_template(
			"{?A?\n#set %x% = first\n|}{?A?\n#set %x% = second\n|}%x%",
			array( 'A' => '1' )
		);
		$this->assertSame( 'Second', $result );
	}

	public function test_inverted_conditional_runs_when_var_absent(): void {
		$result = $this->renderer->process_template(
			'{?!Bonus?Open free demo|Claim bonus}',
			array()
		);
		$this->assertSame( 'Open free demo', $result );
	}

	public function test_malformed_conditional_does_not_throw(): void {
		// Spec §7.2 — balanced malformed forms are guaranteed non-throwing.
		// Don't pin output (post-processing may rearrange spaces); just
		// assert we get a string back and key fragments survive.
		$result = $this->renderer->process_template( '{?VAR}', array() );
		$this->assertIsString( $result );
		$this->assertStringContainsString( 'VAR', $result );
	}

	// =========================================================================
	// `#set` is a macro, `#def` is roll-once
	//
	// These two cases were written for 2.2.0's collapse-once `#set` and are kept
	// as pairs rather than rewritten in place: the behaviour did not disappear,
	// it moved to `#def`, and what `#set` does instead is now the documented
	// (and linted) counterpart. Deleting either half would lose half the
	// contract.
	// =========================================================================

	/**
	 * A counter must print and agree the same number, which is what `#def` buys.
	 *
	 * This is the case 2.2.0 fixed by collapsing `#set` values. The failure it
	 * guards against is not an unresolved count slot but a disagreement between
	 * the printed number and the agreed noun. Deterministic parser picks index
	 * 0 → count 1 → "item".
	 */
	public function test_plural_count_resolves_from_def_enumeration(): void {
		$result = $this->renderer->process_template(
			"#def %n% = {1|4}\nStock %n% {plural %n%: item|items}",
			array()
		);
		$this->assertSame( 'Stock 1 item', $result );
	}

	/**
	 * The same template with `#set` loses the plural block, on purpose.
	 *
	 * A macro is substituted verbatim, so the count slot still holds `{1|4}`
	 * when the plural pass runs and the block resolves to nothing. Pinned so the
	 * consequence is a decision on record rather than a surprise — and so the
	 * validator's macro-in-count diagnostic has something concrete to point
	 * authors away from.
	 */
	public function test_plural_count_from_a_set_macro_drops_the_block(): void {
		$result = $this->renderer->process_template(
			"#set %n% = {1|4}\nStock %n% {plural %n%: item|items}",
			array()
		);
		$this->assertSame( 'Stock 1', $result );
	}

	/**
	 * A `#def` value is rolled ONCE and held, so every reference sees one pick.
	 */
	public function test_def_enumeration_value_is_stable_across_references(): void {
		$calls    = 0;
		$parser   = $this->make_sequence_parser( array( 0, 1 ), $calls );
		$renderer = new Renderer( $parser );

		$result = $renderer->process_template( "#def %g% = {A|B}\nPick %g% %g%", array() );

		$this->assertSame( 'Pick A A', $result );
		$this->assertSame( 1, $calls ); // rolled once, not once per reference.
	}

	/**
	 * A `#set` value is substituted verbatim, so each reference rolls its own.
	 *
	 * Same RNG sequence as the `#def` case above: two draws are consumed here,
	 * one there. That difference in draw count *is* the semantic difference.
	 */
	public function test_set_enumeration_value_re_rolls_at_every_reference(): void {
		$calls    = 0;
		$parser   = $this->make_sequence_parser( array( 0, 1 ), $calls );
		$renderer = new Renderer( $parser );

		$result = $renderer->process_template( "#set %g% = {A|B}\nPick %g% %g%", array() );

		$this->assertSame( 'Pick A B', $result );
		$this->assertSame( 2, $calls );
	}

	/**
	 * A `#set` value carrying a conditional is substituted verbatim and resolves
	 * in the body, so it still sees a variable defined on another line.
	 */
	public function test_set_value_with_conditional_resolves_in_the_body(): void {
		$result = $this->renderer->process_template(
			"#set %cta% = {?bonus?Claim bonus|Deposit}\n#set %bonus% = 1\n%cta%",
			array()
		);
		$this->assertSame( 'Claim bonus', $result );
	}

	/**
	 * The same value under `#def` resolves during the roll, which runs after the
	 * context exists — so `%bonus%` is already visible and the branch is frozen.
	 */
	public function test_def_value_with_conditional_resolves_during_the_roll(): void {
		$result = $this->renderer->process_template(
			"#def %cta% = {?bonus?Claim bonus|Deposit}\n#set %bonus% = 1\n%cta%",
			array()
		);
		$this->assertSame( 'Claim bonus', $result );
	}

	/**
	 * The roll runs after the context is assembled, so a definition can read a
	 * runtime variable. Rolling where the old collapse-once pass sat would have
	 * frozen the literal text `%who%`.
	 */
	public function test_def_resolves_against_runtime_variables(): void {
		$result = $this->renderer->process_template(
			"#def %greeting% = Hello %who%\n%greeting% / %greeting%",
			array( 'who' => 'Bob' )
		);
		$this->assertSame( 'Hello Bob / Hello Bob', $result );
	}

	/**
	 * Runtime still outranks every local, `#def` included.
	 */
	public function test_a_runtime_variable_outranks_a_def_of_the_same_name(): void {
		$result = $this->renderer->process_template(
			"#def %x% = {A|B}\n%x%",
			array( 'x' => 'RUNTIME' )
		);
		$this->assertSame( 'RUNTIME', $result );
	}

	/**
	 * A `#def` can depend on another `#def` through a `#set` alias, which is
	 * invisible in its own text because a macro is expanded at reference time.
	 * Ordering on direct references alone froze `%b%` with `%a%` unexpanded, and
	 * the plural block then vanished for want of a numeric count.
	 */
	public function test_a_def_dependency_hidden_behind_a_set_alias_is_still_ordered(): void {
		$result = $this->renderer->process_template(
			"#def %b% = %s% {plural %s%: item|items}\n#set %s% = %a%\n#def %a% = {1|4}\n%b%",
			array()
		);
		$this->assertSame( '1 item', $result );
	}

	/**
	 * A `[spintax]` shortcode carried in by a variable must reach stage 9 whole.
	 *
	 * Shielding ran once, before the body was processed, so a shortcode arriving
	 * later met the permutation resolver, which reads `[spintax slug="inner"]`
	 * as a single-element permutation and strips the brackets. This predates
	 * `#def` — `#set` and globals lost shortcodes the same way.
	 *
	 * @dataProvider shortcode_carriers
	 */
	public function test_a_shortcode_carried_by_a_variable_still_resolves( string $body ): void {
		$this->make_template( 'inner', 'Inner text' );
		$parent   = $this->make_template( 'outer', $body );
		$renderer = new Renderer( new Parser( static fn( int $min, int $max ): int => $min ) );

		$this->assertStringContainsString( 'Inner text', $renderer->render( $parent ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function shortcode_carriers(): array {
		return array(
			'written in the body'       => array( '[spintax slug="inner"]' ),
			'through a #set'            => array( "#set %frag% = [spintax slug=\"inner\"]\n%frag%" ),
			'through a #def'            => array( "#def %frag% = [spintax slug=\"inner\"]\n%frag%" ),
			// The shortcode enters during the roll's own variable expansion, which is a second
			// entrance the body's shield never sees. Shielding only at the start of the roll left
			// the permutation resolver to eat it.
			'into a #def through a #set' => array( "#set %s% = [spintax slug=\"inner\"]\n#def %frag% = %s%\n%frag%" ),
		);
	}

	public function test_an_empty_value_is_legal_for_both_directives(): void {
		// Post-processing capitalises the opening letter; parentheses rather than brackets because
		// `[…]` is the permutation syntax and stage 8 would consume it.
		$result = $this->renderer->process_template( "#set %x% =\n#def %y% =\nx=(%x%) y=(%y%)", array() );

		$this->assertSame( 'X=() y=()', $result );
	}

	// =========================================================================
	// Expansion budget (spintax-js#69): a render is bounded, includes and all
	//
	// The shared corpus pins that rendering TERMINATES on these shapes, not what the
	// truncated text looks like — the engines expand by different mechanisms (a per-reference
	// tree walk in TS and Python, a whole-text fixpoint in both PHP engines) and stop at
	// different places. So the bound itself, and the literal reference it leaves behind, are
	// pinned here.
	// =========================================================================

	public function test_an_expansion_bomb_renders_instead_of_ending_the_process(): void {
		// `%a%` doubles on every pass and never cycles, so the circular guard cannot fire.
		// Every released engine in the family died on this with a memory fatal.
		$out = $this->renderer->process_template( "#set %a% = %b% %b%\n#set %b% = %a% %a%\n%a%", array() );

		$this->assertLessThan( 4 * Parser::MAX_EXPANSION_CHARS, strlen( $out ) );
		$this->assertMatchesRegularExpression( '/%[ab]%/', $out, 'what the budget could not afford stays a literal reference' );
	}

	public function test_an_ordinary_template_is_nowhere_near_the_expansion_budget(): void {
		$out = $this->renderer->process_template(
			"#set %greeting% = {Hi|Hello}\n#def %n% = 2\n%greeting%, {plural %n%: guest|guests}!",
			array(),
			null,
			'en'
		);

		$this->assertSame( 'Hi, guests!', $out );
	}

	public function test_the_budget_is_per_render_not_per_include(): void {
		// A child template is expanded by its own call, so an allowance created per call is an
		// allowance per subtree: twenty includes of one bomb were twenty budgets. The outermost
		// `process_template()` now opens the allowance once and nested calls inherit it, so the
		// first include spends it and the other nineteen leave their references literal.
		// `render_fresh()` keeps the child out of the render cache, which would otherwise hand
		// includes two to twenty the first include's output and hide what is being measured.
		$this->make_template( 'bomb', "#set %a% = %b% %b%\n#set %b% = %a% %a%\n%a%" );
		$parent = $this->make_template( 'twenty-bombs', implode( "\n", array_fill( 0, 20, '#include "bomb"' ) ) );

		$out = $this->renderer->render_fresh( $parent );

		$this->assertLessThan( 2 * Parser::MAX_EXPANSION_CHARS, strlen( $out ) );
		$this->assertMatchesRegularExpression( '/%[ab]%/', $out );
	}

	public function test_a_second_render_on_the_same_renderer_gets_a_fresh_budget(): void {
		// One Renderer serves a whole Bulk Apply walk, so a spent allowance must close with
		// the render that spent it rather than starve the posts that follow.
		$this->renderer->process_template( "#set %a% = %b% %b%\n#set %b% = %a% %a%\n%a%", array() );

		$this->assertSame( 'Hello World!', $this->renderer->process_template( "#set %x% = World\n{Hello|Hi} %x%!", array() ) );
	}

	public function test_a_child_cut_short_by_the_budget_is_not_cached_under_its_own_key(): void {
		// Includes run in document order and share the allowance, so a child after the bomb
		// renders with nothing left and its references stay literal. The cache key is per
		// template and context — no trace of the parent — so storing that would hand the
		// truncated text to a page that renders the child alone and could afford it.
		$this->make_template( 'bomb', "#set %a% = %b% %b%\n#set %b% = %a% %a%\n%a%" );
		$city   = $this->make_template( 'city', "#set %c% = Berlin\nWelcome to %c%" );
		$parent = $this->make_template( 'bomb-then-city', "#include \"bomb\"\n#include \"city\"" );

		$this->assertStringContainsString( '%c%', $this->renderer->render( $parent ), 'inside the parent the child really is cut short' );
		$this->assertSame( 'Welcome to Berlin', $this->renderer->render( $city ) );
	}

	/**
	 * Rolling definitions is linear, and this is the tripwire.
	 *
	 * Each roll used to be handed a freshly merged copy of the map of rolled values, re-derive
	 * whether any of them carried a NUL, and re-lowercase every key — three passes over a map that
	 * grows by one name per definition. The bound is deliberately far above the measured cost —
	 * 0.05 s for this template, against 18.2 s before the fix — so it says nothing about how fast
	 * the machine is and everything about which roll ran.
	 */
	public function test_rolling_many_definitions_does_not_go_quadratic_again(): void {
		$lines = array();
		for ( $i = 0; $i < 12800; $i++ ) {
			$lines[] = "#def %d{$i}% = {a|b}";
		}
		$lines[] = '%d0%';

		$id = $this->make_template( 'many-definitions', implode( "\n", $lines ) );

		$started = hrtime( true );
		$out     = $this->renderer->render( $id );
		$elapsed = ( hrtime( true ) - $started ) / 1e9;

		$this->assertContains( trim( $out ), array( 'A', 'B' ) );
		$this->assertLessThan( 5.0, $elapsed, sprintf( 'rolling 12 800 definitions took %.3f s', $elapsed ) );
	}
}
