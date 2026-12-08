<?php
/**
 * Spintax parser — recursive-descent, framework-agnostic.
 *
 * Handles GTW-original syntax:
 *   {a|b|c}        — enumeration (pick one)
 *   [<config>a|b|c] — permutation (pick N, shuffle, join)
 *   %var%           — variable reference
 *   #set %var% = v  — variable definition
 *   /#...#/         — comments
 *   /!...!/         — verbatim span (emitted as written)
 *   #include "slug" — template include directive
 *
 * @package Spintax
 */

namespace Spintax\Core\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Spintax template parser.
 */
class Parser {

	/**
	 * Random number generator callable.
	 *
	 * @var callable(int,int):int
	 */
	private $random_fn;

	/**
	 * Whether `expand_variables()` is a subclass's rather than this class's — see
	 * `expansion_is_overridden()`. Null until first asked.
	 *
	 * @var bool|null
	 */
	private ?bool $expansion_overridden = null;

	/**
	 * Base language of the `resolve_permutations()` call in progress — the separator
	 * rule for proclitic conjunctions (spintax-js#90) depends on it. Empty: none known.
	 *
	 * @var string
	 */
	private string $separator_lang = '';

	/**
	 * The one grammar for `#set` and `#def`, shared by the parser and the validator.
	 *
	 * Whitespace classes are restricted to spaces and tabs on purpose. `\s` would
	 * let the engine consume the newlines around `=` and capture the next
	 * directive as the value of an empty one — see
	 * `test_extract_set_directives_empty_value_does_not_swallow_next`.
	 *
	 * The value group is lazy and may be empty: an empty value is legal. The
	 * validator used to disagree and reported `#set %x% =` as malformed while the
	 * parser accepted it; anything checking these directives must build on this
	 * constant rather than write its own pattern.
	 *
	 * Three parts are spelled out where this pattern once leaned on PCRE shorthands,
	 * because the shorthands are not the family's sets (investblog/spintax-js#55, #56):
	 *
	 * - the NAME is `[A-Za-z0-9_]`, not `\w` — under `/u` PCRE2 turns on UCP and `\w`
	 *   matches Cyrillic and accented letters, so `#set %имя% = X` was a valid,
	 *   expanding directive here and a malformed-directive ERROR to every other
	 *   engine. Identifiers are ASCII by contract;
	 * - the ANCHORS are lookarounds over the four ECMAScript line terminators — PCRE's
	 *   `/m` breaks on `\n` alone, the reference also on `\r`, U+2028 and U+2029, so a
	 *   directive after a bare CR existed there and not here;
	 * - the VALUE class excludes those four terminators (the reference's `.` does), and
	 *   the explicit `\r?` keeps a CRLF line's `\r` out of the value — it used to leak
	 *   in, so every value on a Windows-authored template carried a trailing `\r`.
	 */
	public const DIRECTIVE_PATTERN = '/(?:\A|(?<=[\n\r\x{2028}\x{2029}]))[ \t]*#(set|def)[ \t]+%([A-Za-z0-9_]+)%[ \t]*=[ \t]*([^\n\r\x{2028}\x{2029}]*?)[ \t]*\r?(?=\z|[\n\r\x{2028}\x{2029}])/u';

	/**
	 * The same grammar narrowed to `#set`, for `extract_set_directives()` alone.
	 *
	 * It cannot be expressed as a filter over `DIRECTIVE_PATTERN`, because that method must leave
	 * `#def` lines **in the body** rather than strip lines it will not resolve. Kept adjacent to
	 * the constant it mirrors so the two cannot drift apart unnoticed — which is exactly what
	 * happened when four near-copies of this were spread across the parser and the validator.
	 */
	public const SET_DIRECTIVE_PATTERN = '/(?:\A|(?<=[\n\r\x{2028}\x{2029}]))[ \t]*#set[ \t]+%([A-Za-z0-9_]+)%[ \t]*=[ \t]*([^\n\r\x{2028}\x{2029}]*?)[ \t]*\r?(?=\z|[\n\r\x{2028}\x{2029}])/u';

	/**
	 * A `%var%` reference. Shared by expansion and by `#def` dependency discovery, so the two
	 * cannot disagree about what counts as a reference. ASCII, not `\w`, for the same #56
	 * reason as the directive name: `%Имя%` expanded here and stayed literal text in every
	 * other engine.
	 */
	public const VARIABLE_PATTERN = '/%([A-Za-z0-9_]+)%/u';

	/**
	 * An `#include "target"` line — the family rule, with both halves spelled out.
	 *
	 * This used to be `/^[ \t]*#include\s+"([^"]+)"\s*$/mu`, which is NOT the family rule,
	 * in two directions at once (investblog/spintax-js#55):
	 *
	 * - `\s` is the wrong class: the `u` modifier switches on PCRE2_UCP along with UTF, so
	 *   `\s` matches U+0085, U+00A0 and all of `\p{Z}` — this engine took
	 *   `#include<NBSP>"x"` for an include while every other engine in the family printed
	 *   the line verbatim, and `include.unknown-target` is an error, so the widened class
	 *   moved verdicts, not just matches. The gap is the six ASCII characters, written out.
	 * - `^`/`$` under `/m` break on `\n` alone in PCRE; the reference's break on `\r`,
	 *   U+2028 and U+2029 as well. The anchors are spelled out as lookarounds so a bare-CR
	 *   line start is a line start here too — and, like the reference's, the trailing run
	 *   is greedy and backtracks only to a line END, so it may legally swallow whole blank
	 *   lines (a match can cross terminators; scanning resumes past the match, not at the
	 *   next line).
	 *
	 * The corpus pins both halves (`extract/include-*`); measured against `@spintax/core`
	 * over the 33-character whitespace/terminator alphabet and 60 000 include-shaped
	 * differential inputs: zero divergences.
	 */
	public const INCLUDE_PATTERN = '/(?:\A|(?<=[\n\r\x{2028}\x{2029}]))[ \t]*#include[ \t\n\r\f\x0B]+"([^"]+)"[ \t\n\r\f\x0B]*(?=\z|[\n\r\x{2028}\x{2029}])/u';

	/**
	 * Maximum iterations for enumeration/permutation resolution.
	 *
	 * @var int
	 */
	private const MAX_ITERATIONS = 10000;

	/**
	 * Maximum recursion depth for variable expansion.
	 *
	 * @var int
	 */
	private const MAX_VARIABLE_DEPTH = 50;

	/**
	 * Characters one render may produce by expanding `%variables%` (spintax-js#69).
	 *
	 * Depth alone does not bound expansion, only its height: `#set %a% = %b% %b%` over
	 * `#set %b% = %a% %a%` replaces one reference with two every pass, so 51 passes is
	 * 2^51 and a 62-character template ended the process with a memory fatal — in every
	 * engine of the family. Acyclic doubling does the same, so the cycle guard never sees
	 * it. Deliberately far above any real document: the point is to end an explosion, not
	 * to ration ordinary output.
	 */
	public const MAX_EXPANSION_CHARS = 1048576;

	/**
	 * Constructor.
	 *
	 * @param callable|null $random_fn Custom RNG for deterministic testing. Signature: fn(int $min, int $max): int.
	 */
	public function __construct( ?callable $random_fn = null ) {
		$this->random_fn = $random_fn ?? static function ( int $min, int $max ): int {
			return random_int( $min, $max );
		};
	}

	/**
	 * Process a spintax template through all stages.
	 *
	 * This is a convenience method for standalone use. The Renderer calls
	 * individual stage methods for finer control (e.g. inserting #include
	 * resolution between permutations and post-processing).
	 *
	 * @param string $template Raw spintax markup.
	 * @param array  $variables Merged variable context (name => raw value, without % delimiters).
	 * @return string Processed text.
	 *
	 * @throws \RuntimeException If template processing encounters unresolvable syntax.
	 */
	public function process( string $template, array $variables = array() ): string {
		$variables = array_map( array( self::class, 'strip_span_range' ), $variables );
		$text      = $this->strip_comments( $template );
		$extracted = $this->extract_directives( $text );
		$text      = $extracted['body'];
		$all_vars  = array_replace( $extracted['set'], $variables );

		// Caller keys are compared lowercased: `%var%` references are case-insensitive everywhere
		// else, so `['X' => …]` has to outrank `#def %x%` exactly as `['x' => …]` does.
		$caller = array_change_key_case( $variables, CASE_LOWER );

		// Roll `#def` values before expansion, in dependency order — following aliases through
		// everything visible here, caller variables included, not just the local `#set` map. This
		// is the same contract the full pipeline implements, minus the two passes this method does
		// not run at all (conditionals and plurals): a value carrying those is frozen with them
		// unresolved. Callers needing the whole language want `Spintax\Core\Render\Renderer`.
		// Excluded are the definitions that will actually be rolled; one the caller overrides is
		// left in, because the caller's value is what gets substituted and the graph must follow it.
		$aliases = array_diff_key(
			array_change_key_case( $all_vars, CASE_LOWER ),
			array_diff_key( $extracted['def'], $caller )
		);

		foreach ( $this->order_definitions( $extracted['def'], $aliases ) as $name ) {
			if ( array_key_exists( $name, $caller ) ) {
				continue;
			}

			$rolled            = $this->expand_variables( $extracted['def'][ $name ], $all_vars );
			$rolled            = $this->resolve_enumerations( $rolled );
			$all_vars[ $name ] = $this->resolve_permutations( $rolled );
		}

		$text = $this->expand_variables( $text, $all_vars );
		$text = $this->resolve_enumerations( $text );
		$text = $this->resolve_permutations( $text );
		$text = $this->post_process( $text );
		$text = self::decode_verbatim( $text );

		return $text;
	}

	/**
	 * Strip block comments delimited by /# ... #/ — and encode `/! … !/` verbatim spans.
	 *
	 * The projection of {@see project_source()}: every door from author source into the stages
	 * goes through here, so each one carries spans.
	 *
	 * @param string $text Text containing block comments.
	 * @return string Text with comments removed and spans encoded.
	 */
	public function strip_comments( string $text ): string {
		return $this->project_source( $text )['text'];
	}

	/**
	 * First code point of a verbatim-span token, U+F0000, in UTF-8. A text without it holds none.
	 */
	private const VERBATIM_OPEN = "\xF3\xB0\x80\x80";

	/**
	 * The span range U+F0000–U+F1FFF: the token's opener, closer and digits.
	 */
	private const SPAN_RANGE_PATTERN = '/[\x{F0000}-\x{F1FFF}]/u';

	/**
	 * A token: U+F0000, digits U+F1000+n, U+F0001 — well-formed when the digits pair up, one pair
	 * per code point, which decode_verbatim() checks by length. A single possessive class, not a
	 * repeated group `(?:[…]{2})*`: PCRE spends stack on every repetition of a group, and the group
	 * failed (JIT stack exhausted) from about 24,500 characters of span content, which left every
	 * span in the document encoded. The class runs in constant stack at any length.
	 */
	private const VERBATIM_TOKEN_PATTERN = '/\x{F0000}([\x{F1000}-\x{F1FFF}]*+)\x{F0001}/u';

	/**
	 * Scan author source once (spintax-js#92, ADR 0001): the next `/#` or `/!`, whichever comes
	 * first, runs to the first matching closer searched from the END of the opener, so `/!/` does
	 * not close itself. A comment is removed; a span is replaced where it stands by a token that
	 * carries its content, an empty one removed. An opener with no closer is two characters of
	 * text and the scan goes on after it — the reading of `~/\#.*?\#/|/!.*?!/~s`. Outside spans
	 * the span range is stripped, so an author cannot type a ready-made token.
	 *
	 * Every later stage reads the projection, so none of them sees into a span, and the token
	 * rides along wherever text goes: a `#set` value, an `#include` body, a spliced value.
	 * Linear: once a closer is missing from some offset on, it is missing from every later one.
	 *
	 * @param string $text Author source.
	 * @return array{text: string, spans: int, unclosed: int, segments: array<int, array{0: int, 1: int, 2: int, 3: bool}>}
	 *         The projection; spans found (the empty one included); the byte offset of the first
	 *         `/!` with no closer, or -1; segments [projection offset, source start, source end, is token].
	 */
	public function project_source( string $text ): array {
		$out      = '';
		$segments = array();
		$spans    = 0;
		$unclosed = -1;

		$copy = static function ( int $start, int $end ) use ( $text, &$out, &$segments ): void {
			if ( $start >= $end ) {
				return;
			}
			$chunk  = substr( $text, $start, $end - $start );
			$pieces = preg_split( self::SPAN_RANGE_PATTERN, $chunk, -1, PREG_SPLIT_OFFSET_CAPTURE );
			if ( false === $pieces ) {
				$pieces = array( array( $chunk, 0 ) );
			}
			foreach ( $pieces as $piece ) {
				if ( '' === $piece[0] ) {
					continue;
				}
				$segments[] = array( strlen( $out ), $start + $piece[1], $start + $piece[1] + strlen( $piece[0] ), false );
				$out       .= $piece[0];
			}
		};

		$from         = 0;
		$at           = 0;
		$next_comment = -2;
		$next_span    = -2;
		$comment_gone = false;
		$span_gone    = false;
		while ( true ) {
			if ( -1 !== $next_comment && $next_comment < $at ) {
				$found        = strpos( $text, '/#', $at );
				$next_comment = false === $found ? -1 : $found;
			}
			if ( -1 !== $next_span && $next_span < $at ) {
				$found     = strpos( $text, '/!', $at );
				$next_span = false === $found ? -1 : $found;
			}
			if ( -1 === $next_comment && -1 === $next_span ) {
				break;
			}
			$is_span = -1 === $next_comment || ( -1 !== $next_span && $next_span < $next_comment );
			$open    = $is_span ? $next_span : $next_comment;
			$gone    = $is_span ? $span_gone : $comment_gone;
			$close   = $gone ? false : strpos( $text, $is_span ? '!/' : '#/', $open + 2 );
			if ( false === $close ) {
				if ( $is_span ) {
					$span_gone = true;
					if ( -1 === $unclosed ) {
						$unclosed = $open;
					}
				} else {
					$comment_gone = true;
				}
				$at = $open + 2;
				continue;
			}
			$copy( $from, $open );
			if ( $is_span ) {
				++$spans;
				if ( $close > $open + 2 ) {
					$segments[] = array( strlen( $out ), $open, $close + 2, true );
					$out       .= self::encode_verbatim( substr( $text, $open + 2, $close - $open - 2 ) );
				}
			}
			$from = $close + 2;
			$at   = $from;
		}
		$copy( $from, strlen( $text ) );

		return array(
			'text'     => $out,
			'spans'    => $spans,
			'unclosed' => $unclosed,
			'segments' => $segments,
		);
	}

	/**
	 * Map a byte offset in a projection back to the source, through its segments.
	 *
	 * @param array<int, array{0: int, 1: int, 2: int, 3: bool}> $segments From {@see project_source()}.
	 * @param int                                                $offset   Byte offset in the projection.
	 * @return int Byte offset in the source.
	 */
	public static function source_offset( array $segments, int $offset ): int {
		$lo = 0;
		$hi = count( $segments ) - 1;
		if ( $hi < 0 ) {
			return 0;
		}
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi + 1 ) >> 1;
			if ( $segments[ $mid ][0] <= $offset ) {
				$lo = $mid;
			} else {
				$hi = $mid - 1;
			}
		}
		$delta = $offset - $segments[ $lo ][0];
		if ( $delta <= 0 ) {
			return $segments[ $lo ][1];
		}
		if ( $segments[ $lo ][3] ) {
			return $segments[ $lo ][2];
		}
		return min( $segments[ $lo ][1] + $delta, $segments[ $lo ][2] );
	}

	/**
	 * Encode a span's content as a token: U+F0000, then for each code point c the digits
	 * U+F1000 + (c >> 12) and U+F1000 + (c & 0xFFF), then U+F0001. Content that is not valid
	 * UTF-8 cannot be read by code point and is left as it is (no stage of this engine reads such
	 * text either).
	 *
	 * @param string $content Span content.
	 * @return string The token.
	 */
	public static function encode_verbatim( string $content ): string {
		$chars = preg_split( '//u', $content, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return $content;
		}
		$out = self::VERBATIM_OPEN;
		foreach ( $chars as $ch ) {
			$c    = self::code_point( $ch );
			$out .= self::utf8( 0xF1000 + ( $c >> 12 ) ) . self::utf8( 0xF1000 + ( $c & 0xFFF ) );
		}
		return $out . "\xF3\xB0\x80\x81";
	}

	/**
	 * Replace every well-formed token by its content — one pass that never re-reads what it
	 * emitted, so a span whose content is itself a token decodes once. The last step of a render,
	 * after the post-process (ADR 0001 rule 7).
	 *
	 * @param string $text Rendered text.
	 * @return string Text with spans restored.
	 */
	public static function decode_verbatim( string $text ): string {
		if ( false === strpos( $text, self::VERBATIM_OPEN ) ) {
			return $text;
		}
		$decoded = preg_replace_callback(
			self::VERBATIM_TOKEN_PATTERN,
			static function ( array $m ): string {
				// Every digit is four bytes of UTF-8, a pair is eight. An odd count is no token and
				// stays as it is — what the paired pattern did by not matching it.
				if ( 0 !== strlen( $m[1] ) % 8 ) {
					return $m[0];
				}
				$out = '';
				for ( $i = 0, $n = strlen( $m[1] ); $i + 8 <= $n; $i += 8 ) {
					$high = self::code_point( substr( $m[1], $i, 4 ) ) - 0xF1000;
					$low  = self::code_point( substr( $m[1], $i + 4, 4 ) ) - 0xF1000;
					$out .= self::utf8( ( $high << 12 ) | $low );
				}
				return $out;
			},
			$text
		);
		return null === $decoded ? $text : $decoded;
	}

	/**
	 * What a value costs the expansion budget: its length with every token counted as its content
	 * (ADR 0001 rule 7a), so the encoding does not move the point where a bounded expansion stops.
	 *
	 * @param string $value Variable value.
	 * @return int Bytes charged.
	 */
	public static function budget_length( string $value ): int {
		return false === strpos( $value, self::VERBATIM_OPEN ) ? strlen( $value ) : strlen( self::decode_verbatim( $value ) );
	}

	/**
	 * Strip the span range from a runtime value, so data cannot carry a ready-made token past the
	 * template's own sanitising (ADR 0001 rule 4).
	 *
	 * @param string $value Runtime value.
	 * @return string The value without U+F0000–U+F1FFF.
	 */
	public static function strip_span_range( string $value ): string {
		if ( false === strpos( $value, "\xF3\xB0" ) && false === strpos( $value, "\xF3\xB1" ) ) {
			return $value;
		}
		$stripped = preg_replace( self::SPAN_RANGE_PATTERN, '', $value );
		return null === $stripped ? $value : $stripped;
	}

	/**
	 * The code point of one UTF-8 character.
	 *
	 * @param string $ch One character.
	 * @return int
	 */
	private static function code_point( string $ch ): int {
		$b = array_values( (array) unpack( 'C*', $ch ) );
		switch ( count( $b ) ) {
			case 1:
				return $b[0];
			case 2:
				return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
			case 3:
				return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
			default:
				return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
		}
	}

	/**
	 * One code point as UTF-8.
	 *
	 * @param int $cp Code point.
	 * @return string
	 */
	private static function utf8( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Extract #set directives and remove them from the body.
	 *
	 * @param string $text Text containing #set directives.
	 * @return array{body: string, variables: array<string, string>}
	 */
	public function extract_set_directives( string $text ): array {
		// Deliberately `#set` only, matching this method's name and its pre-`#def` contract. Making
		// it strip `#def` too would remove those lines from the body while returning no value for
		// them, so `%x%` would survive into the output as literal text — a directive silently
		// eaten. Callers that want both use `extract_directives()`.
		$variables = array();

		$body = (string) preg_replace_callback(
			self::SET_DIRECTIVE_PATTERN,
			static function ( array $m ) use ( &$variables ): string {
				$variables[ strtolower( $m[1] ) ] = $m[2];
				return '';
			},
			$text
		);

		$body = (string) preg_replace( "/\n{3,}/u", "\n\n", $body );

		return array(
			'body'      => $body,
			'variables' => $variables,
		);
	}

	/**
	 * Order `#def` names so a definition is rendered after everything it depends on.
	 *
	 * Dependencies are followed **through `#set` values**. A `#def` can reach another `#def` by way
	 * of an alias — `#def %b% = %s%` where `#set %s% = %a%` — and because a `#set` is expanded at
	 * reference time, that dependency is invisible in `%b%`'s own text. Discovering only direct
	 * references would roll `%b%` while `%a%` is still raw, and the frozen value would carry an
	 * unexpanded `%a%`.
	 *
	 * A cycle cannot be ordered, so its members are emitted last in declaration order; rendering
	 * them then relies on `expand_variables()`'s own depth guard rather than looping here.
	 *
	 * The sequence is the one a left-to-right sweep produces — walk the names still unplaced, in
	 * source order, taking each whose dependencies are all placed, and repeat — but it is COUNTED
	 * rather than swept. A name's pass is one past every dependency's, and one past that again for
	 * a dependency written BELOW it, which the sweep only saw on its next walk of the list.
	 * Bucketing by pass, source order within a bucket, reproduces the sweep in
	 * O(names + references): the sweep re-tested every pending name against a live `in_array()`
	 * list, and a 1 600-definition chain took 1.2 s.
	 *
	 * Deliberately NOT the reference engine's order. `@spintax/core` places whole rounds at a
	 * time, so it rolls `a, c, b` where this rolls `a, b, c` for `#def %a%` / `#def %b% = %a%` /
	 * `#def %c%`. Every roll draws from the RNG, so the difference is visible in rendered text;
	 * whether that is contract was spintax-js#82, decided 2026-10-03: it is not. Order is visible
	 * only through RNG draws (and at the shared expansion cap), cross-engine RNG sequences are a
	 * non-goal, and changing either side would move seeded output for its own users — so this
	 * engine keeps the one it has always had (spintax-js's conformance README, Known divergences).
	 *
	 * @param array<string, string> $definitions `#def` values, name => raw value.
	 * @param array<string, string> $set_values  `#set` values, name => raw value, for alias hops.
	 * @return list<string> Definition names, dependencies first.
	 */
	public function order_definitions( array $definitions, array $set_values = array() ): array {
		$names    = array_keys( $definitions );
		$position = array();
		$index    = 0;

		foreach ( $names as $name ) {
			$position[ $name ] = $index;
			++$index;
		}

		// `referenced_names()` and `array_keys()` coerce an integer-like name identically, so a
		// reference is a dependency exactly when it is a key here — which is what the sweep's
		// strict `in_array( $dependency, $pending, true )` was asking.
		$dependencies = array();
		$dependents   = array();
		$outstanding  = array();
		$ready        = array();
		$alias_cache  = array();

		foreach ( $definitions as $name => $value ) {
			$deps = array();

			foreach ( $this->referenced_names( $value, $set_values, $alias_cache ) as $reference ) {
				if ( $reference === $name || ! isset( $position[ $reference ] ) ) {
					continue;
				}
				$deps[ $reference ] = true;
			}

			$dependencies[ $name ] = $deps;
			$outstanding[ $name ]  = count( $deps );

			foreach ( $deps as $dependency => $unused ) {
				$dependents[ $dependency ][] = $name;
			}
		}

		foreach ( $names as $name ) {
			if ( 0 === $outstanding[ $name ] ) {
				$ready[] = $name;
			}
		}

		// Pass numbers, worked out in dependency order so a dependency's is always known first.
		$pass = array();

		// Same reason as the queue above: this list grows as names are unblocked.
		for ( $i = 0; isset( $ready[ $i ] ); $i++ ) {
			$name  = $ready[ $i ];
			$level = 1;

			foreach ( $dependencies[ $name ] as $dependency => $unused ) {
				$after = $pass[ $dependency ] + ( $position[ $dependency ] > $position[ $name ] ? 1 : 0 );
				if ( $after > $level ) {
					$level = $after;
				}
			}

			$pass[ $name ] = $level;

			foreach ( $dependents[ $name ] ?? array() as $dependent ) {
				if ( 0 === --$outstanding[ $dependent ] ) {
					$ready[] = $dependent;
				}
			}
		}

		// Walking the names in source order is what puts a bucket in source order — no sort.
		$buckets = array();

		foreach ( $names as $name ) {
			if ( isset( $pass[ $name ] ) ) {
				$buckets[ $pass[ $name ] ][] = $name;
			}
		}

		ksort( $buckets );
		$ordered = array();

		foreach ( $buckets as $bucket ) {
			foreach ( $bucket as $name ) {
				$ordered[] = $name;
			}
		}

		// Whatever a cycle holds back comes last in declaration order — the sweep's no-progress
		// exit, which appended the pending remainder exactly as it stood.
		foreach ( $names as $name ) {
			if ( ! isset( $pass[ $name ] ) ) {
				$ordered[] = $name;
			}
		}

		return $ordered;
	}

	/**
	 * Every variable name a value reaches, hopping through `#set` aliases.
	 *
	 * `$alias_cache` holds each alias value's direct references for the length of ONE ordering
	 * call. Every definition that reaches the same alias used to re-run `preg_match_all` over it,
	 * which is the quadratic half of a graph that leans on aliases. It is a parameter rather than
	 * a field because the caller's `#set` map differs from call to call, and a cache that outlived
	 * the map would answer for the wrong one.
	 *
	 * @param string                      $value       Raw value.
	 * @param array<string, string>       $set_values  `#set` values to follow through.
	 * @param array<string, list<string>> $alias_cache Per-call memo, name => direct references.
	 * @return list<string> Referenced names, lowercased.
	 */
	private function referenced_names( string $value, array $set_values, array &$alias_cache = array() ): array {
		$queue = $this->direct_references( $value );
		$seen  = array();

		// An index, not `array_shift()`: shifting reindexes the whole queue on every pop.
		// `isset()` rather than a counted bound, because the queue GROWS as aliases are hopped
		// and a length read once would stop short.
		for ( $i = 0; isset( $queue[ $i ] ); $i++ ) {
			$name = $queue[ $i ];

			if ( isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;

			if ( array_key_exists( $name, $set_values ) ) {
				$key = (string) $name;

				if ( ! isset( $alias_cache[ $key ] ) ) {
					$alias_cache[ $key ] = $this->direct_references( $set_values[ $name ] );
				}

				foreach ( $alias_cache[ $key ] as $next ) {
					$queue[] = $next;
				}
			}
		}

		return array_keys( $seen );
	}

	/**
	 * The `%var%` names written literally in a string.
	 *
	 * @param string $text Text to scan.
	 * @return list<string> Names, lowercased.
	 */
	private function direct_references( string $text ): array {
		if ( ! preg_match_all( self::VARIABLE_PATTERN, $text, $matches ) ) {
			return array();
		}

		return array_map( 'strtolower', $matches[1] );
	}

	/**
	 * Extract `#set` and `#def` directives and remove them from the body.
	 *
	 * `#set` is a macro: the value is substituted at every `%var%` reference and
	 * whatever brackets it holds resolve independently each time. `#def` is
	 * roll-once: the value is rendered a single time and the result is held for
	 * every reference. Both share one grammar, deliberately — see
	 * `DIRECTIVE_PATTERN`.
	 *
	 * `occurrences` preserves every directive line in source order, including
	 * duplicates that the `set` / `def` maps flatten away. A validator cannot
	 * report a collision it can no longer see, so the raw list is the contract.
	 *
	 * @param string $text Text containing directives.
	 * @return array{body: string, set: array<string, string>, def: array<string, string>, occurrences: list<array{kind: string, name: string, value: string, line: int}>}
	 */
	public function extract_directives( string $text ): array {
		$occurrences = array();

		if ( preg_match_all( self::DIRECTIVE_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			// Match offsets ascend, so the line number resumes from the previous match
			// instead of recounting from offset 0 — a fresh count per occurrence made
			// directive-heavy documents quadratic, on the render path too (the renderer
			// extracts directives the same way).
			$cursor_offset = 0;
			$cursor_line   = 1;
			foreach ( $matches as $match ) {
				$offset = (int) $match[0][1];
				if ( $offset > $cursor_offset ) {
					$cursor_line  += substr_count( $text, "\n", $cursor_offset, $offset - $cursor_offset );
					$cursor_offset = $offset;
				}

				$occurrences[] = array(
					'kind'  => strtolower( $match[1][0] ),
					'name'  => strtolower( $match[2][0] ),
					'value' => $match[3][0],
					'line'  => $cursor_line,
				);
			}
		}

		$set = array();
		$def = array();

		foreach ( $occurrences as $occurrence ) {
			if ( 'def' === $occurrence['kind'] ) {
				$def[ $occurrence['name'] ] = $occurrence['value'];
			} else {
				$set[ $occurrence['name'] ] = $occurrence['value'];
			}
		}

		$body = (string) preg_replace( self::DIRECTIVE_PATTERN, '', $text );

		// Collapse blank lines left by stripped directives.
		$body = (string) preg_replace( "/\n{3,}/u", "\n\n", $body );

		return array(
			'body'        => $body,
			'set'         => $set,
			'def'         => $def,
			'occurrences' => $occurrences,
		);
	}

	/**
	 * Expand %var% references iteratively until none remain — or the budget runs out.
	 *
	 * When the budget runs out, the text is returned AS IS: partial expansion, the
	 * still-unresolved reference left literal. This used to throw, which the Renderer
	 * caught into an empty string — so a circular `#set` published '' where every
	 * other engine in the family publishes the partially-expanded text. Render never
	 * throws on template content; the validator is where the cycle is reported.
	 * Measured against the reference and the Python engine on self-cycles, mutual
	 * cycles, literal-accumulating knots and 50/51/52-deep chains: identical output
	 * on every shape (investblog/spintax-js#57).
	 *
	 * The loop runs `<=` MAX_VARIABLE_DEPTH — 51 passes, not 50. The reference
	 * counts RECURSION depth 0..50 inclusive, one substitution per level, so its
	 * hop budget is 51; for this textual fixpoint the two are equivalent shape for
	 * shape, and the mutual cycle `%a%↔%b%` is the parity witness: an odd budget
	 * leaves `%b%` (the reference's answer), an even one leaves `%a%`.
	 *
	 * @param string $text     Text with %var% references.
	 * @param array  $variables name => raw value (names without %).
	 * @param int|null $shared_budget Expansion allowance shared across one render; null ⇒ a per-call one.
	 * @return string Text with variables expanded.
	 */
	public function expand_variables( string $text, array $variables, ?int &$shared_budget = null ): string {
		// Normalise variable keys to lowercase.
		$normalised = array();
		foreach ( $variables as $k => $v ) {
			$normalised[ strtolower( $k ) ] = $v;
		}

		// Straight to the loop, not through `expand_normalised_variables()`: that one hands work
		// BACK to this method when a subclass has overridden it, and going the other way round
		// would be a cycle.
		return $this->expand_prepared( $text, $normalised, $shared_budget );
	}

	/**
	 * `expand_variables()` for a caller that has already lowercased its keys.
	 *
	 * Rebuilding that map costs O(names) on EVERY call, and rolling `#def` values calls this once
	 * per definition against a map that grows by one name per definition — 6 400 independent
	 * definitions spent 527 ms of their 577 on the rebuild alone. The roll in `Renderer` builds
	 * its map itself, out of directive names that `extract_directives()` has already lowercased
	 * over a `RenderContext` that normalises on the way in, so it can say so and skip it.
	 *
	 * A separate method rather than a fourth parameter on `expand_variables()`: that one is public
	 * on a non-final class, and adding a parameter to it makes every existing override
	 * signature-incompatible — a fatal error, not a deprecation.
	 *
	 * The promise is not checked. Passing `Foo` here silently loses `%foo%`, so a caller that is
	 * not certain wants `expand_variables()`.
	 *
	 * @param string $text      Text with %var% references.
	 * @param array  $variables name => raw value, keys ALREADY lowercased.
	 * @param int|null $shared_budget Expansion allowance shared across one render; null ⇒ a per-call one.
	 * @return string Text with variables expanded.
	 */
	public function expand_normalised_variables( string $text, array $variables, ?int &$shared_budget = null ): string {
		// A subclass that overrides `expand_variables()` used to intercept definition rolls too,
		// because that is the method the rolls called. This one is a shortcut past the key pass,
		// not a new seam past the subclass, so where there is an override it hands the work back
		// and pays the normalisation it always paid.
		if ( $this->expansion_is_overridden() ) {
			return $this->expand_variables( $text, $variables, $shared_budget );
		}

		return $this->expand_prepared( $text, $variables, $shared_budget );
	}

	/**
	 * Does `expand_variables()` belong to a subclass?
	 *
	 * Asked once per parser and remembered — a render rolls definitions in a loop, and the answer
	 * cannot change for the life of the object.
	 */
	private function expansion_is_overridden(): bool {
		if ( null === $this->expansion_overridden ) {
			$declared                   = new \ReflectionMethod( $this, 'expand_variables' );
			$this->expansion_overridden = self::class !== $declared->getDeclaringClass()->getName();
		}

		return $this->expansion_overridden;
	}

	/**
	 * The expansion loop itself, over a map whose keys are already lowercase.
	 *
	 * @param string   $text          Text with %var% references.
	 * @param array    $normalised    name => raw value, keys lowercased.
	 * @param int|null $shared_budget Expansion allowance; null ⇒ a per-call one.
	 * @return string
	 */
	private function expand_prepared( string $text, array $normalised, ?int &$shared_budget ): string {
		// A caller that threads its own counter gets ONE allowance for the whole render,
		// includes and all: each included body is expanded by its own call, so a budget
		// local to this method is a budget per subtree. Fifty `#include` lines over one
		// 62-character bomb turned 690 bytes into 57 MB in the JS engine before its budget
		// moved up a level. Standalone callers keep the per-call allowance.
		$budget = &$shared_budget;
		if ( null === $budget ) {
			$budget = self::MAX_EXPANSION_CHARS;
		}

		for ( $i = 0; $i <= self::MAX_VARIABLE_DEPTH; $i++ ) {
			$changed = false;
			$text    = preg_replace_callback(
				self::VARIABLE_PATTERN,
				static function ( array $m ) use ( $normalised, &$changed, &$budget ): string {
					$name = strtolower( $m[1] );
					if ( ! isset( $normalised[ $name ] ) ) {
						return $m[0];
					}
					// Out of budget ⇒ the reference stays literal, exactly as an
					// undefined name does. No new output shape, and rendering still
					// never throws on content.
					if ( $budget <= 0 ) {
						return $m[0];
					}
					$budget -= self::budget_length( $normalised[ $name ] );
					$changed = true;
					return $normalised[ $name ];
				},
				$text
			);

			if ( ! $changed ) {
				break;
			}
		}

		return $text;
	}

	/**
	 * Resolve all enumerations {a|b|c} from innermost outward.
	 *
	 * @param string $text Text containing enumeration syntax.
	 * @return string Text with enumerations resolved.
	 *
	 * @throws \RuntimeException If resolution exceeds maximum iterations.
	 */
	public function resolve_enumerations( string $text ): string {
		$iteration = 0;

		do {
			$text = preg_replace_callback(
				'/\{([^{}]*)\}/u',
				function ( array $m ): string {
					$options = $this->split_top_level( $m[1] );
					if ( empty( $options ) ) {
						return '';
					}
					return $options[ $this->random_int( 0, count( $options ) - 1 ) ];
				},
				$text,
				-1,
				$count
			);

			if ( ++$iteration >= self::MAX_ITERATIONS ) {
				throw new \RuntimeException( 'Enumeration resolution exceeded maximum iterations.' );
			}
		} while ( $count > 0 );

		return $text;
	}

	/**
	 * Resolve all permutations [<config>a|b|c] from innermost outward.
	 *
	 * @param string $text Text containing permutation syntax.
	 * @param string $lang Render locale (raw, e.g. "ar" / "ar_SA"). Empty: no language-specific separator rule.
	 * @return string Text with permutations resolved.
	 *
	 * @throws \RuntimeException If resolution exceeds maximum iterations.
	 */
	public function resolve_permutations( string $text, string $lang = '' ): string {
		$previous_lang        = $this->separator_lang;
		$parts                = preg_split( '/[-_]/', strtolower( $lang ), 2 );
		$this->separator_lang = $parts[0] ?? '';
		try {
			return $this->resolve_permutations_in( $text );
		} finally {
			$this->separator_lang = $previous_lang;
		}
	}

	/**
	 * The loop behind `resolve_permutations()`, under the language it set.
	 *
	 * @param string $text Text containing permutation syntax.
	 * @return string Text with permutations resolved.
	 *
	 * @throws \RuntimeException If resolution exceeds maximum iterations.
	 */
	private function resolve_permutations_in( string $text ): string {
		$iteration = 0;

		do {
			$text = preg_replace_callback(
				'/\[([^\[\]]*)\]/u',
				function ( array $m ): string {
					return $this->process_permutation( $m[1] );
				},
				$text,
				-1,
				$count
			);

			if ( ++$iteration >= self::MAX_ITERATIONS ) {
				throw new \RuntimeException( 'Permutation resolution exceeded maximum iterations.' );
			}
		} while ( $count > 0 );

		return $text;
	}

	/**
	 * Lightweight sentence and whitespace correction.
	 *
	 * Processing order matters — URLs, emails and domains are shielded
	 * from punctuation/capitalisation rules via placeholders.
	 *
	 * Pipeline:
	 *   1. Shield URLs, emails, domains → placeholders
	 *   2. Collapse duplicate whitespace
	 *   3. Fix punctuation spacing
	 *   4. Capitalise sentences
	 *   5. Restore placeholders
	 *
	 * @param string $text   Text to post-process.
	 * @param string $locale Render locale (raw, e.g. "tr" / "az_AZ"); only its base language is read, by the
	 *                       capitalisers (spintax-js#94). Empty: no language rule.
	 * @return string Cleaned-up text.
	 */
	public function post_process( string $text, string $locale = '' ): string {
		// Turkish and Azerbaijani pair dotted i with İ and dotless ı with I (spintax-js#94), so a
		// sentence opening on i gets İ there. An explicit mapping: mb_strtoupper() has no locale,
		// and the engines must agree.
		$parts = preg_split( '/[-_]/', strtolower( $locale ), 2 );
		$upper = in_array( $parts[0] ?? '', array( 'tr', 'az' ), true )
			? static fn( string $c ): string => 'i' === $c ? 'İ' : mb_strtoupper( $c, 'UTF-8' )
			: static fn( string $c ): string => mb_strtoupper( $c, 'UTF-8' );
		// Whether the CALLER's own text carries a NUL decides how step 12 restores. Read it
		// here, before the shield mints any of its own — afterwards the two are
		// indistinguishable.
		$input_has_nul                   = str_contains( $text, "\x00" );
		$placeholders                    = array();
		$counter                         = 0;
		// A TLD is a label in ONE case (spintax-js#79): `example.com` and `ASP.NET` are domains, `compact.Game`
		// is a sentence glued to the next one. Letters without case (\p{Lo}, \p{Lm}) fit either branch, so a CJK or
		// Arabic TLD stays a domain. The branch is caseless-off inside patterns that carry /i.
		$domain_part                     = '(?:(?:(?:xn--)?[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*)\.)+(?:xn--[a-z0-9\-]{2,59}|(?-i:[\p{Ll}\p{Lm}\p{Lo}][\p{Ll}\p{Lm}\p{Lo}\p{N}-]{1,62}|[\p{Lu}\p{Lt}\p{Lm}\p{Lo}][\p{Lu}\p{Lt}\p{Lm}\p{Lo}\p{N}-]{1,62}))';
		$store_placeholder               = static function ( string $value, string $prefix ) use ( &$placeholders, &$counter ): string {
			$key                  = "\x00{$prefix}_{$counter}\x00";
			$placeholders[ $key ] = $value;
			++$counter;
			return $key;
		};
		$store_with_trailing_punctuation = static function ( string $value, string $prefix ) use ( $store_placeholder ): string {
			if ( preg_match( '/([.,;:!]+)$/u', $value, $m ) ) {
				$suffix = $m[1];
				$value  = substr( $value, 0, -strlen( $suffix ) );

				if ( '' === $value ) {
					return $suffix;
				}

				return $store_placeholder( $value, $prefix ) . $suffix;
			}

			return $store_placeholder( $value, $prefix );
		};

		// 1. Shield: URIs — full URLs (with protocol) and mailto:/tel: (no //
		// authority) — in ONE pass. Must run before the email/domain passes,
		// otherwise the address is carved out from under the prefix, leaving a
		// bare 'mailto:'/'tel:' whose colon then gets a space injected, producing
		// a malformed link.
		//
		// One pass, not two: a URI body runs to the first delimiter, so the two
		// match sets overlap whenever one URI carries the other's scheme, and the
		// second pass then runs into a placeholder the first had minted —
		// 'mailto:sales@x.com?body=see%20https://shop.x.com/cart' stored a value
		// containing URL_0's key, the restore was already past that key, and the
		// engine emitted a raw U+0000. Either pass order damages whichever URI
		// runs second; a single alternation has no second pass. U+0000 is excluded
		// from the body class for the caller-supplied case (spintax-js#53).
		//
		// A `//` scheme is a URI even with no body: prose that names the protocol
		// — `(https://)` — got a space after its colon, `(https: //)`. `mailto:`
		// and `tel:` still need one, or a sentence-initial `Tel: 555` would be
		// shielded from the capitaliser as a bare `tel`.
		$text = preg_replace_callback(
			'~(?:(?:https?|ftp)://[^\x00\s<>"\')\]]*|(?:mailto|tel):[^\x00\s<>"\')\]]+)~iu',
			static function ( array $m ) use ( $store_with_trailing_punctuation ): string {
				$prefix = preg_match( '~^(?:mailto|tel):~i', $m[0] ) ? 'URI' : 'URL';

				return $store_with_trailing_punctuation( $m[0], $prefix );
			},
			$text
		);

		// 2. Shield: email addresses.
		// The local run is taken possessively and a run that is no email is skipped whole: its class holds no
		// '@', so every start inside it meets the same '@' — or none — and fails where the first start failed.
		// Retrying from each of them made a long run, or a long domain the TLD rule rejects, quadratic.
		$text = preg_replace_callback(
			'~[a-z0-9._%+\-]++(?:@' . $domain_part . '\b|(*SKIP)(*FAIL))~iu',
			static function ( array $m ) use ( $store_placeholder ): string {
				return $store_placeholder( $m[0], 'EMAIL' );
			},
			$text
		);

		// 2a. Shield: a token that BEGINS with a dot — `.NET`, `.gitignore`,
		// `.env.local`, `.xlsx`, `.5` — so the punctuation passes do not take its
		// dot for a sentence end: `and .NET` was `and. NET`, `the .apk file` was
		// `the. Apk file` (spintax-js#91). A token starts after the subject start,
		// whitespace, an opening bracket, a quote, a tag or a path separator
		// (`src/.env`, `dir\.env`) — an explicit set, so `See...and more` keeps its ellipsis.
		// The tail takes dots (`.tar.gz`) and releases trailing punctuation
		// (`.NET.`). Before the domain pass, or `env.local` is shielded as a domain
		// first and the leading dot is left bare.
		$text = preg_replace_callback(
			'/(?<=^|\s|[(\[{>\/\\\\\'"«»‹›“”‘’])\.[\p{L}\p{N}][\p{L}\p{N}_.\-]*/u',
			static function ( array $m ) use ( $store_with_trailing_punctuation ): string {
				return $store_with_trailing_punctuation( $m[0], 'DOTTOK' );
			},
			$text
		);

		// 3. Shield: bare domains (ASCII + punycode + IDN).
		// Matches: example.com, sub.domain.co.uk, xn--e1afmapc.xn--p1ai, etc.
		// Requires dot-separated labels ending with a 2-63 char TLD that
		// contains at least one letter (excludes pure numbers like 3.14).
		// A chain of labels that is no domain is skipped whole: a later start in the chain could only match
		// with a TLD the first start could reach too. Retrying from every label made `a.a.…a.Game` quadratic
		// once a one-case TLD rejected `Game` (spintax-js#79), and `a.a.…a` was so already.
		$text = preg_replace_callback(
			'~\b(?:' . $domain_part . '\b|(?>(?:(?:xn--)?[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\.)*)(?:(?:xn--)?[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*)?(*SKIP)(*FAIL))~iu',
			static function ( array $m ) use ( $store_placeholder ): string {
				return $store_placeholder( $m[0], 'DOM' );
			},
			$text
		);

		// 4. Shield: decimal numbers (3.14, 100.5).
		$text = preg_replace_callback(
			'/\b\d+\.\d+\b/',
			static function ( array $m ) use ( &$placeholders, &$counter ): string {
				$key                  = "\x00NUM_{$counter}\x00";
				$placeholders[ $key ] = $m[0];
				++$counter;
				return $key;
			},
			$text
		);

		// 5a. Shield: abbreviations (e.g. etc.).
		// Requires at least two dotted groups, so plain "A." still ends a sentence.
		$text = preg_replace_callback(
			'/\b(?:\p{L}{1,2}\.\s*){2,}/u',
			static function ( array $m ) use ( $store_placeholder ): string {
				return $store_placeholder( $m[0], 'ABBR' );
			},
			$text
		);

		// 5b. Shield: single-token abbreviations from a curated whitelist.
		// Step 5a needs 2+ dotted groups, so single-word abbreviations like
		// "соц.", "эл.", "г.", "Mr." look like sentence ends and step 9
		// would capitalise the next word ("соц. Сети", "эл. Почты"). The
		// whitelist below enumerates forms common enough in editorial copy
		// to be worth shielding by name. Case-insensitive — covers both
		// sentence-initial "Соц." and inline "соц.". A real sentence end
		// (like "ОК.", "А.") is intentionally NOT in the list — the parser
		// can't tell those from a real period.
		$single_abbrevs = array(
			// Russian — common editorial / address / unit shorthands.
			'соц',
			'эл',
			'см',
			'ср',
			'ст',
			'ул',
			'пр',
			'пер',
			'г',
			'р',
			'руб',
			'коп',
			'тыс',
			'млн',
			'млрд',
			'трлн',
			'доп',
			'напр',
			'прим',
			'изд',
			'обл',
			'респ',
			'стр',
			'табл',
			'рис',
			'мин',
			'макс',
			'тел',
			'факс',
			// English — titles, business suffixes, common editorial.
			'etc',
			'vs',
			'Mr',
			'Mrs',
			'Ms',
			'Dr',
			'Prof',
			'Sr',
			'Jr',
			'Inc',
			'Ltd',
			'Co',
			'Corp',
			'No',
			'St',
			'Ave',
			'Blvd',
		);
		$single_abbr_re = '/(?<![\p{L}\p{N}])(?:' . implode( '|', $single_abbrevs ) . ')\.(?=\s|$|<)/iu';
		$text           = preg_replace_callback(
			$single_abbr_re,
			static function ( array $m ) use ( $store_placeholder ): string {
				return $store_placeholder( $m[0], 'ABBR' );
			},
			$text
		);

		// 6. Whitespace cleanup.
		$text = preg_replace( '/[ \t]{2,}/u', ' ', $text );

		// 7. Punctuation spacing.
		// Remove whitespace BEFORE punctuation: "word ," becomes "word,".
		$text = preg_replace( '/\s+([,;:!?.])/u', '$1', $text );
		// A CLOSER — what closes the quotation or aside the mark ends inside: '"Is it audited?", the
		// figure', '(see above.)', '«Как дела?», и ушёл', '"Yes," he said'. No space goes between the
		// mark and a closer ('"Is it audited? ",' before); what follows the closer is left as written.
		// ')' and ']' never open, so they always close. A quote is read by what follows its run, not by
		// its shape — '“' opens English and closes German, '"' does both everywhere: whitespace, the end,
		// a tag, the end of a tag, .,;:!?…, ')', ']' or a dash follow a closing quote. Anything else — a
		// word, a number, '(', '$', a placeholder — keeps the space it always got; the cost is an opening
		// quote glued to the mark before a follower ('is it?"—no"'). Every shorter run ends at another
		// quote, which is not on that list, so a run is only ever read whole.
		$closer = '[)\]]|[\'"«»‹›“”‘’]+(?=\s|$|<|\/?>|[.,;:!?…)\]—–])';
		// Ensure space AFTER comma/semicolon/colon unless followed by
		// digit, whitespace, end, tag or closer. Placeholders (\x00) are allowed;
		// they will be restored later and need the space before them.
		$text = preg_replace( '/([,;:])(?!\d)(?!\s|$|<|' . $closer . ')/u', '$1 ', $text );
		// Ensure space AFTER sentence-ending punctuation (.!?) with same rules. The class matches a
		// RUN of marks, and the run must be complete (`(?![.!?])`): "..." and "?!" are ONE sentence
		// end, not several, so the space belongs after the run and never inside it. The guard is what
		// forces that — a greedy `+` on its own still backtracks INTO the run to satisfy the
		// lookaheads, which turns "Wow!!!" into "Wow!! !" and "Wait... what" into "Wait.. . what".
		$text = preg_replace( '/([.!?]+)(?![.!?])(?!\d)(?!\s|$|<|' . $closer . ')/u', '$1 ', $text );

		// 7a. Sentence openers: Spanish OPENS a question/exclamation with an inverted mark, so the
		// mark binds to the word it opens ("¿ qué" becomes "¿qué"). Runs BEFORE capitalisation, so
		// the passes below see the real first letter instead of a space.
		$text = preg_replace( '/([¿¡])\s+/u', '$1', $text );

		// 8-11. Capitalisation.
		// Between a sentence boundary and the first letter there can be a RUN of HTML tags, SENTENCE
		// OPENERS (¿ ¡ — Spanish is the only European language whose punctuation OPENS a sentence)
		// and whitespace, in any order and any number. Two shapes the earlier rule missed:
		// "¡¿Qué haces?!" (RAE's question-exclamation) opens with TWO marks, and
		// "<p>¿<a href="/ayuda">Necesitas ayuda</a>?</p>" puts a tag AFTER the opener.
		// The capitalisers upper-case the first CHARACTER after the boundary, and an inverted mark
		// has no uppercase form, so whatever $lead fails to cover silently keeps a lowercase first
		// letter. The opener set stays deliberately narrow: quotes and brackets both open AND close,
		// and capitalising after them would mangle list markers ("Elige una. (a) primero").
		$lead = '(?:<[^>]+>|[¿¡]|\s)*';

		// 8. Capitalise first letter (skip leading HTML tags and sentence openers).
		$text = preg_replace_callback(
			'/^(' . $lead . ')(\p{Ll})/u',
			static fn( array $m ): string => $m[1] . $upper( $m[2] ),
			$text
		);

		// 9. Capitalise after sentence-ending punctuation.
		// For example: "text. Next", "text.</p><p>next" and "Hola. ¿<em>Qué</em> tal?".
		$text = preg_replace_callback(
			'/([.!?…])(' . $lead . ')(\p{Ll})/u',
			static fn( array $m ): string => $m[1] . $m[2] . $upper( $m[3] ),
			$text
		);

		// 10. Capitalise after block-level HTML tags.
		// Covers p, h1-h6, li, blockquote, div, td, th. The /i is for the tag name (<P>, <LI>) only;
		// the letter is pinned case-sensitive with (?-i:…). PCRE2 10.45 made a caseless \p{Ll} match
		// every cased letter, as Perl does, so under a bare /i the titlecase digraph ǅ (U+01C5) became
		// Ǆ on a PHP linked against PCRE2 10.45+ and stayed ǅ on an older one. Pinned, the class means
		// lower case on every PCRE2 (corpus postprocess/titlecase-letter-after-block-tag-is-kept).
		$text = preg_replace_callback(
			'/(<\/?(?:p|h[1-6]|li|blockquote|div|td|th)[^>]*>' . $lead . ')((?-i:\p{Ll}))/ui',
			static fn( array $m ): string => $m[1] . $upper( $m[2] ),
			$text
		);

		// 11. Capitalise after line breaks.
		$text = preg_replace_callback(
			'/(\n' . $lead . ')(\p{Ll})/u',
			static fn( array $m ): string => $m[1] . $upper( $m[2] ),
			$text
		);

		// 12. Restore placeholders.
		//
		// `str_replace` with array arguments is a repeated SUBSTRING substitution: it rewrites
		// every occurrence of each key, not only the one the shield placed. `strtr` with a map
		// is a TOKEN substitution — one left-to-right pass, longest match, no rescan of what it
		// emitted. They are not the same function, and the difference is reachable from text
		// carrying no NUL at all: two adjacent placeholders can sandwich author text that spells
		// a key, so one token's CLOSING delimiter, that text and the next token's OPENING
		// delimiter form a third occurrence of a key that really was minted. Delimiters are not
		// owned by the token that placed them. Rendering `https://a.io e.g. URL_0mailto:x@y.io`,
		// `str_replace` substitutes the forgery, destroys two real tokens and returns raw NUL
		// bytes; `strtr` returns the text intact (spintax-js#54).
		//
		// So the choice is made on the caller's input, not on the algorithm: `strtr` whenever the
		// input carries no NUL — which is all real input, and the answer the family agreed on —
		// and the substring form only for the ambiguous corner where the delimiters no longer
		// pair as the shield placed them. Pinned by the shared corpus fixture
		// `postprocess/adjacent-placeholders-around-a-key-name`.
		if ( ! empty( $placeholders ) ) {
			$text = $input_has_nul
				? str_replace( array_keys( $placeholders ), array_values( $placeholders ), $text )
				: strtr( $text, $placeholders );
		}

		return trim( $text );
	}

	/**
	 * Find #include directives in text.
	 *
	 * @param string $text Text to search for #include directives.
	 * @return array<array{slug: string, line: int, start: int, length: int}>
	 */
	public function find_include_directives( string $text ): array {
		$includes = array();

		if ( preg_match_all( self::INCLUDE_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			// Ascending offsets — resume the line count from the previous match.
			$cursor_offset = 0;
			$cursor_line   = 1;
			foreach ( $matches[0] as $i => $full_match ) {
				$offset = $full_match[1];
				if ( $offset > $cursor_offset ) {
					$cursor_line  += substr_count( $text, "\n", $cursor_offset, $offset - $cursor_offset );
					$cursor_offset = $offset;
				}
				$line = $cursor_line;

				$includes[] = array(
					'slug'   => self::decode_verbatim( $matches[1][ $i ][0] ),
					'line'   => $line,
					'start'  => $offset,
					'length' => strlen( $full_match[0] ),
				);
			}
		}

		return $includes;
	}

	/**
	 * Replace #include directives in text using a resolver callback.
	 *
	 * @param string   $text     Text that may contain #include directives.
	 * @param callable $resolver fn(string $slug_or_id): string — returns rendered content.
	 * @return string Text with includes resolved.
	 */
	public function resolve_includes( string $text, callable $resolver ): string {
		return preg_replace_callback(
			self::INCLUDE_PATTERN,
			// A span in the ref reaches the host decoded (ADR 0001 rule 6): it never sees a token.
			static fn( array $m ): string => $resolver( self::decode_verbatim( $m[1] ) ),
			$text
		);
	}

	/**
	 * Split text by | respecting {} and [] nesting.
	 *
	 * @param string $text Text to split by top-level pipe characters.
	 * @return string[]
	 */
	private function split_top_level( string $text ): array {
		$parts         = array();
		$current       = '';
		$brace_depth   = 0;
		$bracket_depth = 0;
		$len           = strlen( $text );

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $text[ $i ];

			if ( '{' === $ch ) {
				++$brace_depth;
				$current .= $ch;
			} elseif ( '}' === $ch ) {
				--$brace_depth;
				$current .= $ch;
			} elseif ( '[' === $ch ) {
				++$bracket_depth;
				$current .= $ch;
			} elseif ( ']' === $ch ) {
				--$bracket_depth;
				$current .= $ch;
			} elseif ( '|' === $ch && 0 === $brace_depth && 0 === $bracket_depth ) {
				$parts[] = $current;
				$current = '';
			} else {
				$current .= $ch;
			}
		}

		$parts[] = $current;
		return $parts;
	}

	/**
	 * Process a single permutation expression (content between [ and ]).
	 *
	 * @param string $content Permutation content without outer brackets.
	 * @return string Resolved permutation result.
	 */
	private function process_permutation( string $content ): string {
		$extracted = $this->extract_permutation_config( $content );
		$config    = $extracted['config'];
		$body      = $extracted['content'];

		$raw_parts = $this->split_top_level( $body );
		$elements  = $this->extract_per_element_separators( $raw_parts );

		if ( empty( $elements ) ) {
			return '';
		}

		$total   = count( $elements );
		$sep     = $config['sep'];
		$lastsep = $config['lastsep'] ?? $sep;

		// When only maxsize is set, minsize defaults to 1 (not total).
		// When only minsize is set, maxsize defaults to total.
		// When neither is set, both default to total (use all elements).
		$has_min = null !== $config['minsize'];
		$has_max = null !== $config['maxsize'];

		if ( $has_min && $has_max ) {
			$minsize = $config['minsize'];
			$maxsize = $config['maxsize'];
		} elseif ( $has_min ) {
			$minsize = $config['minsize'];
			$maxsize = $total;
		} elseif ( $has_max ) {
			$minsize = 1;
			$maxsize = $config['maxsize'];
		} else {
			$minsize = $total;
			$maxsize = $total;
		}

		$minsize = max( 1, min( $minsize, $total ) );
		$maxsize = max( $minsize, min( $maxsize, $total ) );

		$pick = $this->random_int( $minsize, $maxsize );

		$this->shuffle_array( $elements );
		$selected = array_slice( $elements, 0, $pick );

		return $this->join_with_separators( $selected, $sep, $lastsep );
	}

	/**
	 * Extract optional <config> prefix from permutation content.
	 *
	 * @param string $content Raw permutation content.
	 * @return array{config: array, content: string}
	 */
	private function extract_permutation_config( string $content ): array {
		$trimmed = ltrim( $content );

		if ( '' === $trimmed || '<' !== $trimmed[0] ) {
			return array(
				'config'  => $this->default_permutation_config(),
				'content' => $content,
			);
		}

		$end = $this->find_config_end( $trimmed, 0 );
		if ( -1 === $end ) {
			return array(
				'config'  => $this->default_permutation_config(),
				'content' => $content,
			);
		}

		$config_str = substr( $trimmed, 1, $end - 1 );
		$remaining  = substr( $trimmed, $end + 1 );

		if ( $this->looks_like_html_start_tag( $config_str, $remaining ) ) {
			return array(
				'config'  => $this->default_permutation_config(),
				'content' => $content,
			);
		}

		return array(
			'config'  => $this->parse_config_string( $config_str ),
			'content' => $remaining,
		);
	}

	/**
	 * Find closing > of a config block, respecting quoted strings.
	 *
	 * @param string $text  Text to search.
	 * @param int    $start Start position (opening <).
	 * @return int Position of closing > or -1 if not found.
	 */
	private function find_config_end( string $text, int $start ): int {
		$in_quote = false;
		$len      = strlen( $text );

		for ( $i = $start + 1; $i < $len; $i++ ) {
			if ( '"' === $text[ $i ] ) {
				$in_quote = ! $in_quote;
			}
			if ( '>' === $text[ $i ] && ! $in_quote ) {
				return $i;
			}
		}

		return -1;
	}

	/**
	 * Parse a config string into parameters.
	 *
	 * Supports two forms:
	 *   - Full config:  minsize=2;maxsize=3;sep=", ";lastsep=" and "
	 *   - Single separator: , (literal separator string)
	 *
	 * @param string $str Config string to parse.
	 * @return array Parsed configuration parameters.
	 */
	private function parse_config_string( string $str ): array {
		$config = $this->default_permutation_config();

		// Detect full config by presence of known key names with =.
		if ( preg_match( '/\b(?:minsize|maxsize|sep|lastsep)\s*=/i', $str ) ) {
			if ( preg_match( '/minsize\s*=\s*(\d+)/i', $str, $m ) ) {
				$config['minsize'] = (int) $m[1];
			}
			if ( preg_match( '/maxsize\s*=\s*(\d+)/i', $str, $m ) ) {
				$config['maxsize'] = (int) $m[1];
			}
			// sep="value" — negative lookbehind excludes "lastsep".
			if ( preg_match( '/(?<!last)sep\s*=\s*"([^"]*)"/i', $str, $m ) ) {
				$config['sep'] = $m[1];
			}
			if ( preg_match( '/lastsep\s*=\s*"([^"]*)"/i', $str, $m ) ) {
				$config['lastsep'] = $m[1];
			}
		} else {
			// Single separator string.
			$config['sep']     = $str;
			$config['lastsep'] = $str;
		}

		return $config;
	}

	/**
	 * Detect whether a leading <...> block is actually an HTML start tag.
	 *
	 * This avoids mis-parsing permutations like [<li>item</li>|...] as if
	 * `<li>` were the permutation config.
	 *
	 * @param string $tag_text  Inner contents of the leading <...> block.
	 * @param string $remaining Text that follows the closing >.
	 * @return bool True when the block should be treated as HTML, not config.
	 */
	private function looks_like_html_start_tag( string $tag_text, string $remaining ): bool {
		$trimmed = trim( $tag_text );
		if ( '' === $trimmed ) {
			return false;
		}

		if ( ! preg_match( '/^([a-zA-Z][a-zA-Z0-9-]*)(?:\s+[^>]*)?\/?$/', $trimmed, $m ) ) {
			return false;
		}

		$tag_name = strtolower( $m[1] );

		if ( str_ends_with( $trimmed, '/' ) ) {
			return true;
		}

		return 1 === preg_match(
			'/<\/' . preg_quote( $tag_name, '/' ) . '\s*>/i',
			$remaining
		);
	}

	/**
	 * Default permutation configuration.
	 */
	private function default_permutation_config(): array {
		return array(
			'minsize' => null,
			'maxsize' => null,
			'sep'     => ' ',
			'lastsep' => null,
		);
	}

	/**
	 * Extract per-element separators from raw split parts.
	 *
	 * A trailing `< sep >` in part[i] becomes the custom_sep of the element from part[i+1].
	 *
	 * @param array $raw_parts Raw string array from split_top_level.
	 * @return array<array{text: string, custom_sep: string|null}> Elements with optional per-element separators.
	 */
	private function extract_per_element_separators( array $raw_parts ): array {
		$elements    = array();
		$pending_sep = null;

		foreach ( $raw_parts as $i => $part ) {
			$trailing_sep = null;

			// Check for trailing <sep> (only on non-last parts).
			if ( $i < count( $raw_parts ) - 1 ) {
				$extracted = $this->extract_trailing_sep( $part );
				if ( null !== $extracted ) {
					$part         = $extracted['text'];
					$trailing_sep = $extracted['sep'];
				}
			}

			$text = trim( $part );
			if ( '' !== $text ) {
				$elements[] = array(
					'text'       => $text,
					'custom_sep' => $pending_sep,
				);
			}

			$pending_sep = $trailing_sep;
		}

		return $elements;
	}

	/**
	 * Detect a per-element separator `< sep >` at the end of a raw part string.
	 *
	 * @param string $part Raw part text.
	 * @return array{text: string, sep: string}|null Extracted text and separator, or null.
	 */
	private function extract_trailing_sep( string $part ): ?array {
		$trimmed = rtrim( $part );
		$len     = strlen( $trimmed );

		if ( 0 === $len || '>' !== $trimmed[ $len - 1 ] ) {
			return null;
		}

		// Find the matching '<' scanning backward.
		$open_pos = -1;
		for ( $i = $len - 2; $i >= 0; $i-- ) {
			if ( '<' === $trimmed[ $i ] ) {
				$open_pos = $i;
				break;
			}
			// Another '>' before finding '<' — nested/complex, bail.
			if ( '>' === $trimmed[ $i ] ) {
				return null;
			}
		}

		if ( -1 === $open_pos ) {
			return null;
		}

		$inner         = substr( $trimmed, $open_pos + 1, $len - $open_pos - 2 );
		$inner_trimmed = trim( $inner );

		// HTML tag detection: closing tag </x>, self-closing <x/>, or tag with attributes <x ...>.
		if (
			str_starts_with( $inner_trimmed, '/' )
			|| str_ends_with( $inner_trimmed, '/' )
			|| preg_match( '/^[a-zA-Z][a-zA-Z0-9]*\s/', $inner_trimmed )
		) {
			return null;
		}

		return array(
			'text' => substr( $trimmed, 0, $open_pos ),
			'sep'  => $inner,
		);
	}

	/**
	 * Separators that join bare: every letter in a script written without spaces between
	 * words — Han, Hiragana, Katakana and the prolonged-sound marks U+30FC/U+FF70, which
	 * are Script=Common (spintax-js#87), then Thai, Lao, Khmer and Myanmar (#90).
	 *
	 * The lookahead keeps this Script, not Script_Extensions. PCRE2 10.40 and later read
	 * `\p{Han}` as Script_Extensions, which adds the letters excluded here (〆 〼, the kana
	 * repeat marks U+3031–3035, the halfwidth sound marks U+FF9E/FF9F, and U+02BC under
	 * Thai); the reference engine and the ports read Script, and so does an older PCRE2.
	 */
	private const UNSPACED_SEPARATOR = '/^(?:(?![\x{02BC}\x{3006}\x{303C}\x{3031}-\x{3035}\x{FF9E}\x{FF9F}])[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\x{FF70}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}])+$/u';

	/**
	 * Conjunctions written attached to the next word, by base language (spintax-js#90):
	 * Arabic و ("and") and ف ("and then"), Hebrew ו ("and"). Keyed by language, not script —
	 * Persian and Urdu write the same و as a word of its own. `letter` tests the first
	 * character of the next element; U+0640 is excluded to stay Script (see above).
	 */
	private const PROCLITICS = array(
		'ar' => array(
			'words'  => array( "\u{0648}", "\u{0641}" ),
			'letter' => '/^(?!\x{0640})(?=\p{L})\p{Arabic}/u',
		),
		'he' => array(
			'words'  => array( "\u{05D5}" ),
			'letter' => '/^(?=\p{L})\p{Hebrew}/u',
		),
	);

	/**
	 * Auto-pad purely alphabetic separators with spaces.
	 *
	 * Except a separator in a script written without spaces between words, which joins
	 * bare (`和`, `และ` — see UNSPACED_SEPARATOR); Hangul and mixed-script separators keep
	 * the padding. And except a proclitic conjunction in its language (spintax-js#90):
	 * under `ar`, و keeps the space before it and none after when the next element starts
	 * with an Arabic letter — `الكازينو والبث` — and both spaces before anything else, a
	 * Latin brand say: `و Evolution`. The author's own spaces around it change nothing.
	 *
	 * @param string $sep  Separator string.
	 * @param string $next Text of the element the separator goes in front of.
	 * @return string The separator as it joins.
	 */
	private function pad_separator_if_needed( string $sep, string $next ): string {
		$trimmed = trim( $sep );
		if ( '' === $trimmed ) {
			return $sep;
		}
		$proclitic = self::PROCLITICS[ $this->separator_lang ] ?? null;
		if ( null !== $proclitic && in_array( $trimmed, $proclitic['words'], true ) ) {
			return preg_match( $proclitic['letter'], $next ) ? ' ' . $trimmed : ' ' . $trimmed . ' ';
		}
		if ( preg_match( '/^\p{L}+$/u', $trimmed ) && ! preg_match( self::UNSPACED_SEPARATOR, $trimmed ) ) {
			return ' ' . $trimmed . ' ';
		}
		return $sep;
	}

	/**
	 * Fisher-Yates shuffle using the custom RNG.
	 *
	 * @param array $arr Array of element structs to shuffle in place.
	 */
	private function shuffle_array( array &$arr ): void {
		$n = count( $arr );
		for ( $i = $n - 1; $i > 0; $i-- ) {
			$j         = $this->random_int( 0, $i );
			$tmp       = $arr[ $i ];
			$arr[ $i ] = $arr[ $j ];
			$arr[ $j ] = $tmp;
		}
	}

	/**
	 * Join elements with separators. Per-element custom_sep overrides globals.
	 *
	 * @param array  $elements   Array of element structs with text and custom_sep.
	 * @param string $global_sep Separator between non-final items.
	 * @param string $global_lastsep Separator before the last item.
	 * @return string Joined string.
	 */
	private function join_with_separators( array $elements, string $global_sep, string $global_lastsep ): string {
		$count = count( $elements );

		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $elements[0]['text'];
		}

		$parts = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( 0 === $i ) {
				$parts[] = $elements[ $i ]['text'];
			} else {
				if ( null !== $elements[ $i ]['custom_sep'] ) {
					$sep = $elements[ $i ]['custom_sep'];
				} elseif ( $i === $count - 1 ) {
					$sep = $global_lastsep;
				} else {
					$sep = $global_sep;
				}
				$parts[] = $this->pad_separator_if_needed( $sep, $elements[ $i ]['text'] );
				$parts[] = $elements[ $i ]['text'];
			}
		}

		return implode( '', $parts );
	}

	/**
	 * Generate a random integer using the configured RNG.
	 *
	 * @param int $min Minimum value (inclusive).
	 * @param int $max Maximum value (inclusive).
	 * @return int Random integer between min and max.
	 */
	private function random_int( int $min, int $max ): int {
		if ( $min === $max ) {
			return $min;
		}
		return ( $this->random_fn )( $min, $max );
	}
}
