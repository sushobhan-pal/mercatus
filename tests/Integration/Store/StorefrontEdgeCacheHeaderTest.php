<?php
/**
 * Public store responses are edge-cacheable; nothing actor-specific is (TM-38, PLAT-3, PLAT-9).
 *
 * @package Mercatus\Core\Tests
 */

declare( strict_types=1 );

namespace Mercatus\Core\Tests\Integration\Store;

use Mercatus\Core\Tests\Integration\Catalog\CatalogTestHelpers;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The store list and a listed store send the public L3 headers and an ETag, and a known ETag gets 304. An
 * owner previewing their hidden store, context=edit, an administrator's filtered list and /me/store are
 * private, so a CDN never serves them to someone else.
 */
final class StorefrontEdgeCacheHeaderTest extends WP_UnitTestCase {

	use CatalogTestHelpers;

	private const PUBLIC = 'public, max-age=60, stale-while-revalidate=300';

	public function testPublicReadsAreEdgeCacheable(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		wp_set_current_user( 0 );

		$page = $this->call( 'GET', '/stores/' . $vendor['slug'] );
		$this->assertSame( self::PUBLIC, $page->get_headers()['Cache-Control'] ?? null );
		$this->assertMatchesRegularExpression( '/^"v\d+"$/', $this->etag( $page ) );
		$this->assertSame( self::PUBLIC, $this->call( 'GET', '/stores' )->get_headers()['Cache-Control'] ?? null );

		$again = new WP_REST_Request( 'GET', '/mercatus/v1/stores/' . $vendor['slug'] );
		$again->set_header( 'If-None-Match', $this->etag( $page ) );
		$this->assertSame( 304, rest_do_request( $again )->get_status() );
	}

	public function testTheCatalogsPublicReadsAreEdgeCacheable(): void {
		$vendor = $this->vendorWithStore();
		$this->openMyStore();
		$id = (int) $this->createProduct()['id'];
		$this->data( $this->call( 'POST', '/me/products/' . $id . '/publish' ), 200 );
		wp_set_current_user( 0 );

		foreach ( array( '/catalog/offers?store=' . $vendor['slug'], '/catalog/products/' . $id . '/offers' ) as $route ) {
			$parts   = explode( '?', $route, 2 );
			$request = new WP_REST_Request( 'GET', '/mercatus/v1' . $parts[0] );
			parse_str( $parts[1] ?? '', $query );
			$request->set_query_params( $query );
			$page = rest_do_request( $request );
			$this->assertSame( self::PUBLIC, $page->get_headers()['Cache-Control'] ?? null, $route );
			$request->set_header( 'If-None-Match', $this->etag( $page ) );
			$this->assertSame( 304, rest_do_request( $request )->get_status(), $route );
		}
	}

	public function testTheCategorySchemaAttributeValuesAndWholeCatalogAreEdgeCacheable(): void {
		$administrator = $this->userAs( 'administrator' );
		$category      = wp_insert_term( 'Clothing', 'product_cat' );
		$this->assertIsArray( $category );
		wp_set_current_user( $administrator );
		$material = $this->data(
			$this->call(
				'POST',
				'/attributes',
				array(
					'name' => 'Material',
					'type' => 'select',
				)
			),
			201
		);
		wp_set_current_user( 0 );

		foreach ( array( '/catalog/categories/' . (string) $category['term_id'] . '/schema', '/catalog/attributes/' . (string) $material['id'] . '/terms', '/catalog/offers' ) as $route ) {
			$request = new WP_REST_Request( 'GET', '/mercatus/v1' . $route );
			$page    = rest_do_request( $request );
			$this->assertSame( self::PUBLIC, $page->get_headers()['Cache-Control'] ?? null, $route );
			$request->set_header( 'If-None-Match', $this->etag( $page ) );
			$this->assertSame( 304, rest_do_request( $request )->get_status(), $route );
		}
	}

	public function testActorSpecificResponsesArePrivate(): void {
		$vendor = $this->vendorWithStore();

		$this->assertSame( 'private, no-cache', $this->call( 'GET', '/stores/' . $vendor['slug'] )->get_headers()['Cache-Control'] ?? null, 'The owner previewing their hidden store.' );
		$this->assertSame( 'private, no-cache', $this->call( 'GET', '/me/store' )->get_headers()['Cache-Control'] ?? null );
		$this->assertSame( 'private, no-cache', $this->call( 'GET', '/stores/' . $vendor['store_id'], array( 'context' => 'edit' ) )->get_headers()['Cache-Control'] ?? null, 'Every field, with context=edit.' );
		$this->assertSame( 'private, no-cache', $this->asAdministrator( 'GET', '/stores', array( 'status' => 'active' ) )->get_headers()['Cache-Control'] ?? null );
	}
}
