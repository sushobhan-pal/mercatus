<?php
/**
 * Materialized category paths (CAT-3, CTL-30).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Domain;

/**
 * A category's path lists its ancestors' IDs and its own, top first, between slashes: `/12/45/301/`. A branch
 * is then a prefix, so one indexed prefix query finds everything in it, and a moved branch is one string
 * replacement. Depth counts the ancestors, so a top-level category is at depth 0.
 */
final class CategoryPath {

	/**
	 * The path of a category under the given ancestors, top first.
	 *
	 * @param list<int> $ancestors Ancestors, top first.
	 * @param int       $id        The category.
	 */
	public static function of( array $ancestors, int $id ): string {
		return '/' . implode( '', array_map( static fn( int $ancestor ): string => $ancestor . '/', array( ...$ancestors, $id ) ) );
	}

	/**
	 * The IDs on a path, top first.
	 *
	 * @param string $path Path.
	 * @return list<int>
	 */
	public static function ids( string $path ): array {
		$ids = array();
		foreach ( explode( '/', trim( $path, '/' ) ) as $part ) {
			if ( ctype_digit( $part ) && (int) $part > 0 ) {
				$ids[] = (int) $part;
			}
		}

		return $ids;
	}

	/**
	 * How many ancestors a path has: 0 at the top level.
	 *
	 * @param string $path Path.
	 */
	public static function depth( string $path ): int {
		return max( 0, count( self::ids( $path ) ) - 1 );
	}

	/**
	 * Whether a path lies in a branch, the branch's own category included.
	 *
	 * @param string $path   Path.
	 * @param string $branch The branch's path.
	 */
	public static function within( string $path, string $branch ): bool {
		return '' !== $branch && str_starts_with( $path, $branch );
	}

	/**
	 * A path after its branch moved: the branch's old path replaced by its new one.
	 *
	 * @param string $path Path.
	 * @param string $from The branch's old path.
	 * @param string $to   Its new path.
	 */
	public static function moved( string $path, string $from, string $to ): string {
		return self::within( $path, $from ) ? $to . substr( $path, strlen( $from ) ) : $path;
	}

	/**
	 * Every category's path, from each one's parent. A category whose parent is unknown, or that would be its
	 * own ancestor, starts at the top level, so a damaged tree still gives every category one path.
	 *
	 * @param array<int, int> $parents Category => parent, 0 at the top level.
	 * @return array<int, string>
	 */
	public static function forest( array $parents ): array {
		$paths = array();
		foreach ( array_keys( $parents ) as $id ) {
			$chain   = array();
			$seen    = array();
			$prefix  = '/';
			$current = $id;
			while ( true ) {
				if ( isset( $paths[ $current ] ) ) {
					$prefix = $paths[ $current ];
					break;
				}
				$chain[]          = $current;
				$seen[ $current ] = true;
				$parent           = $parents[ $current ] ?? 0;
				if ( $parent <= 0 || ! array_key_exists( $parent, $parents ) || isset( $seen[ $parent ] ) ) {
					break;
				}
				$current = $parent;
			}
			for ( $i = count( $chain ) - 1; $i >= 0; --$i ) {
				$prefix               .= $chain[ $i ] . '/';
				$paths[ $chain[ $i ] ] = $prefix;
			}
		}

		return $paths;
	}

	/**
	 * Which categories have no children.
	 *
	 * @param array<int, int> $parents Category => parent, 0 at the top level.
	 * @return array<int, bool>
	 */
	public static function leaves( array $parents ): array {
		$with_children = array_flip( array_values( $parents ) );
		$leaves        = array();
		foreach ( array_keys( $parents ) as $id ) {
			$leaves[ $id ] = ! isset( $with_children[ $id ] );
		}

		return $leaves;
	}
}
