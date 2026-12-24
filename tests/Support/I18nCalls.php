<?php

declare(strict_types=1);

namespace TMQ\Tests\Support;

/**
 * Reads the translation calls out of PHP source by its tokens.
 *
 * A call's text argument is a literal or a concatenation of literals
 * (`core-templates.php` builds its email bodies that way); anything else
 * cannot be extracted by xgettext either, so it is reported as unreadable
 * rather than skipped. A method or a function declaration with the same
 * name (`->__(`, `function __(`) is not a call.
 */
final class I18nCalls {

	/**
	 * Function name => the positions of its text arguments.
	 */
	public const FUNCTIONS = array(
		'__'           => array( 0 ),
		'_e'           => array( 0 ),
		'esc_html__'   => array( 0 ),
		'esc_html_e'   => array( 0 ),
		'esc_attr__'   => array( 0 ),
		'esc_attr_e'   => array( 0 ),
		'_n'           => array( 0, 1 ),
		'_x'           => array( 0 ),
		'esc_html_x'   => array( 0 ),
		'esc_attr_x'   => array( 0 ),
		'_nx'          => array( 0, 1 ),
		'_n_noop'      => array( 0, 1 ),
	);

	/**
	 * `strings` holds each call's catalogue key, its singular text; `plurals`
	 * pairs a plural call's singular with its plural.
	 *
	 * @return array{calls: int, strings: list<string>, plurals: list<array{0: string, 1: string}>, unreadable: list<string>}
	 */
	public static function scan( string $source, string $label = 'source' ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);
		$calls      = 0;
		$strings    = array();
		$unreadable = array();
		$plurals    = array();
		$count      = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( ! is_array( $t ) || ! in_array( $t[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$name = ltrim( $t[1], '\\' );
			if ( ! isset( self::FUNCTIONS[ $name ] ) || '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
				continue;
			}
			$prev = $tokens[ $i - 1 ] ?? null;
			if ( is_array( $prev ) && in_array( $prev[0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW ), true ) ) {
				continue;
			}
			++$calls;
			$args   = self::arguments( $tokens, $i + 2 );
			$values = array();
			foreach ( self::FUNCTIONS[ $name ] as $position ) {
				$value = self::literal( $args[ $position ] ?? array() );
				if ( null === $value ) {
					$unreadable[] = "{$label}:{$t[2]} {$name}() argument " . ( $position + 1 );
				}
				$values[] = $value;
			}
			if ( null !== $values[0] ) {
				$strings[] = $values[0];
			}
			if ( 2 === count( $values ) && null !== $values[0] && null !== $values[1] ) {
				$plurals[] = array( $values[0], $values[1] );
			}
		}
		return array(
			'calls'      => $calls,
			'strings'    => $strings,
			'plurals'    => $plurals,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * The top-level arguments of the call whose first token is at $start.
	 *
	 * @param list<mixed> $tokens Tokens without whitespace or comments.
	 * @return list<list<mixed>>
	 */
	private static function arguments( array $tokens, int $start ): array {
		$args  = array( array() );
		$depth = 0;
		for ( $j = $start, $n = count( $tokens ); $j < $n; $j++ ) {
			$t = $tokens[ $j ];
			if ( in_array( $t, array( '(', '[', '{' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( in_array( $t, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $t && 0 === $depth ) {
				$args[] = array();
				continue;
			}
			$args[ count( $args ) - 1 ][] = $t;
		}
		return $args;
	}

	/**
	 * The value of a literal or a concatenation of literals, or null.
	 *
	 * @param list<mixed> $arg One argument's tokens.
	 */
	private static function literal( array $arg ): ?string {
		if ( array() === $arg ) {
			return null;
		}
		$value = '';
		foreach ( $arg as $k => $t ) {
			if ( 1 === $k % 2 ) {
				if ( '.' !== $t ) {
					return null;
				}
				continue;
			}
			if ( ! is_array( $t ) || T_CONSTANT_ENCAPSED_STRING !== $t[0] ) {
				return null;
			}
			// A constant-encapsed string holds no variable, so PHP evaluating
			// it is the exact decoding of its escapes, nothing more.
			$value .= eval( 'return ' . $t[1] . ';' );
		}
		return 1 === count( $arg ) % 2 ? $value : null;
	}
}
