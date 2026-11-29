/**
 * The vendor's Products screen and product form (CTL-5, CTL-6, CTL-20, CTL-22).
 */
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, test, vi } from 'vitest';
import apiFetch from '@wordpress/api-fetch';
import Products from '../../ui/src/screens/Products';
import {
	changesBetween,
	combinations,
	fromLocalInput,
	toLocalInput,
	valuesOf,
} from '../../ui/src/screens/ProductForm';
import { ok } from './fixtures';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

/**
 * A product as /me/products/{id} returns it.
 *
 * @param {Object} [overrides] Fields to change.
 * @return {Object} The product.
 */
function product( overrides = {} ) {
	return {
		id: 41,
		type: 'simple',
		status: 'draft',
		product_status: 'draft',
		status_reason: '',
		vendor_id: 12,
		offer: { id: 7, status: 'paused' },
		name: 'Old map',
		description: '',
		short_description: '',
		sku: 'MAP-1',
		virtual: false,
		weight: '',
		length: '',
		width: '',
		height: '',
		categories: [],
		tags: [],
		attributes: [],
		variations: [],
		stock: {
			manage_stock: true,
			quantity: '5',
			stock_status: 'instock',
			backorders: 'no',
		},
		regular_price: '20',
		sale_price: null,
		sale_starts_at: null,
		sale_ends_at: null,
		effective_price: '20',
		url: 'http://example.org/?p=41',
		created_at: '2026-11-11T10:00:00Z',
		updated_at: '2026-11-11T10:00:00Z',
		version: 3,
		...overrides,
	};
}

/**
 * An empty page.
 *
 * @return {Object} A page.
 */
function empty() {
	return { items: [], per_page: 100, next_cursor: null, has_more: false };
}

describe( 'product form', () => {
	test( 'sends only the fields that changed, with dates in UTC', () => {
		const before = valuesOf( product() );
		const after = {
			...before,
			name: 'Older map',
			sale_price: '15',
			sale_ends_at: '2026-11-20T10:00',
			tags: [ 'Antique' ],
		};

		expect( changesBetween( before, after ) ).toEqual( {
			name: 'Older map',
			sale_price: '15',
			sale_ends_at: new Date( '2026-11-20T10:00' ).toISOString(),
			tags: [ 'Antique' ],
		} );
		expect( changesBetween( before, before ) ).toEqual( {} );
		expect( fromLocalInput( '' ) ).toBe( '' );
		expect( fromLocalInput( toLocalInput( '2026-11-20T10:00:00Z' ) ) ).toBe(
			'2026-11-20T10:00:00.000Z'
		);
	} );

	test( 'sends attributes and variations as complete lists, existing variations by ID', () => {
		const before = valuesOf(
			product( {
				type: 'variable',
				attributes: [ { name: 'Fit', values: [ 'S' ] } ],
				variations: [
					{
						id: 51,
						attributes: { Fit: 'S' },
						sku: '',
						regular_price: '10',
						sale_price: null,
						enabled: true,
					},
				],
			} )
		);
		const attributes = [ { name: 'Fit', values: [ 'S', 'M' ] } ];
		const after = {
			...before,
			attributes,
			variations: [
				...before.variations,
				...combinations( attributes, before.variations ),
			],
		};

		const changes = changesBetween( before, after );
		expect( changes.attributes ).toEqual( attributes );
		expect( changes.variations ).toEqual( [
			{
				id: 51,
				attributes: { Fit: 'S' },
				sku: '',
				regular_price: '10',
				sale_price: '',
				enabled: true,
				image_id: 0,
			},
			{
				attributes: { Fit: 'M' },
				sku: '',
				regular_price: '',
				sale_price: '',
				enabled: true,
				image_id: 0,
			},
		] );
	} );

	test( "sends the images in order by ID, and a variation's image by its ID", () => {
		const map = { id: 5, url: 'u5', thumbnail: 't5', alt: '' };
		const back = { id: 6, url: 'u6', thumbnail: 't6', alt: '' };
		const before = valuesOf(
			product( {
				type: 'variable',
				images: [ map, back ],
				variations: [
					{
						id: 51,
						attributes: { Fit: 'S' },
						sku: '',
						regular_price: '10',
						sale_price: null,
						enabled: true,
						image: map,
					},
				],
			} )
		);

		expect( changesBetween( before, before ) ).toEqual( {} );
		expect(
			changesBetween( before, { ...before, images: [ back, map ] } )
		).toEqual( { images: [ 6, 5 ] } );
		const changes = changesBetween( before, {
			...before,
			variations: [ { ...before.variations[ 0 ], image: back } ],
		} );
		expect( changes.variations[ 0 ] ).toMatchObject( {
			id: 51,
			image_id: 6,
		} );
		expect( changes.variations[ 0 ] ).not.toHaveProperty( 'image' );
	} );

	test( 'sends only the translations that changed, each with its own text', () => {
		const fr = {
			id: 88,
			name: 'Vieille carte',
			short_description: '',
			description: '',
			slug: 'vieille-carte',
			variations: [],
		};
		const before = valuesOf(
			product( {
				language: 'en',
				translations: {
					fr,
					de: { ...fr, id: null, name: '', slug: '' },
				},
			} )
		);

		expect( changesBetween( before, before ) ).toEqual( {} );
		const changes = changesBetween( before, {
			...before,
			translations: {
				...before.translations,
				fr: { ...fr, name: 'Très vieille carte' },
			},
		} );
		expect( changes ).toEqual( {
			translations: {
				fr: {
					name: 'Très vieille carte',
					short_description: '',
					description: '',
					slug: 'vieille-carte',
					variations: [],
				},
			},
		} );
	} );

	test( 'adds only the combinations that are missing', () => {
		const attributes = [
			{ name: 'Fit', values: [ 'S', 'M' ] },
			{ name: 'Colour', values: [ 'Red' ] },
		];
		const added = combinations( attributes, [
			{ attributes: { colour: 'red', fit: 's' } },
		] );

		expect( added.map( ( variation ) => variation.attributes ) ).toEqual( [
			{ Fit: 'M', Colour: 'Red' },
		] );
		expect( combinations( [ { name: '', values: [] } ], [] ) ).toEqual(
			[]
		);
	} );
} );

describe( 'Products screen', () => {
	test( 'lists the products with their state, price and stock', async () => {
		apiFetch.mockImplementation( () =>
			Promise.resolve(
				ok( {
					...empty(),
					items: [
						{
							id: 41,
							type: 'simple',
							name: 'Old map',
							sku: 'MAP-1',
							status: 'pending',
							effective_price: '20',
							min_price: '20',
							max_price: '20',
							stock_status: 'instock',
							stock_quantity: '5',
						},
						{
							id: 42,
							type: 'variable',
							name: 'Linen shirt',
							sku: '',
							status: 'published',
							effective_price: '10',
							min_price: '10',
							max_price: '12',
							stock_status: 'outofstock',
							stock_quantity: null,
						},
					],
				} )
			)
		);
		render( <Products param="" /> );

		expect(
			await screen.findByRole( 'link', { name: 'Old map' } )
		).toHaveAttribute( 'href', '#/products/41' );
		expect(
			within( screen.getByRole( 'table' ) ).getByText(
				'Waiting for review'
			)
		).toBeInTheDocument();
		expect( screen.getByText( '10 – 12' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Out of stock' ) ).toBeInTheDocument();
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toContain(
			'/mercatus/v1/me/products'
		);
	} );

	test( 'creates a draft once, with an Idempotency-Key, and opens it', async () => {
		apiFetch.mockImplementation( ( { method } ) => {
			if ( method === 'POST' ) {
				return Promise.resolve( ok( product( { id: 77 } ) ) );
			}
			return Promise.resolve( ok( empty() ) );
		} );
		render( <Products param="new" /> );

		await userEvent.type( screen.getByLabelText( 'Name' ), 'Old map' );
		await userEvent.type( screen.getByLabelText( 'Regular price' ), '20' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Create draft' } )
		);

		const post = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'POST'
		)[ 0 ];
		expect( post.path ).toContain( '/mercatus/v1/me/products' );
		expect( post.headers[ 'Idempotency-Key' ] ).toMatch( /.{8,}/ );
		expect( post.data ).toMatchObject( {
			type: 'simple',
			name: 'Old map',
			regular_price: '20',
			stock: { manage_stock: false },
		} );
		await vi.waitFor( () =>
			expect( window.location.hash ).toBe( '#/products/77' )
		);
	} );

	test( "shows a rejected product's reason and publishes it again", async () => {
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
				return Promise.resolve( ok( empty() ) );
			}
			if ( method === 'POST' ) {
				return Promise.resolve(
					ok( product( { status: 'pending' } ) )
				);
			}
			return Promise.resolve(
				ok(
					product( {
						status: 'rejected',
						product_status: 'rejected',
						status_reason: 'Add a photo of the back.',
					} ),
					{ ETag: '"v3"' }
				)
			);
		} );
		render( <Products param="41" /> );

		// Notices are also announced in a hidden live region, so the text can appear twice.
		expect(
			await screen.findAllByText( /Add a photo of the back\./ )
		).not.toHaveLength( 0 );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Publish' } )
		);

		const post = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'POST'
		)[ 0 ];
		expect( post.path ).toContain( '/mercatus/v1/me/products/41/publish' );
	} );

	test( 'adds images from the library, makes one the main image, and saves them by ID', async () => {
		const library = [
			{
				id: 9,
				url: 'http://example.org/uploads/back.jpg',
				thumbnail_url: 'http://example.org/uploads/back-150x150.jpg',
				mime: 'image/jpeg',
				bytes: 2048,
				width: 400,
				height: 300,
				created_at: '2026-11-22T10:00:00Z',
			},
		];
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
				return Promise.resolve( ok( empty() ) );
			}
			if ( path.startsWith( '/mercatus/v1/me/media' ) ) {
				return Promise.resolve( ok( { ...empty(), items: library } ) );
			}
			if ( method === 'PATCH' ) {
				return Promise.resolve( ok( product() ) );
			}
			return Promise.resolve(
				ok(
					product( {
						images: [
							{
								id: 8,
								url: 'http://example.org/uploads/front.jpg',
								thumbnail:
									'http://example.org/uploads/front-300x300.jpg',
								alt: 'Front',
							},
						],
					} ),
					{ ETag: '"v3"' }
				)
			);
		} );
		render( <Products param="41" /> );

		expect(
			await screen.findByRole( 'img', { name: 'Front' } )
		).toBeInTheDocument();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Add images' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		await userEvent.click(
			await within( dialog ).findByRole( 'button', { name: 'back.jpg' } )
		);
		await userEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Add 1 image' } )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Make main' } )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save product' } )
		);

		const patch = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'PATCH'
		)[ 0 ];
		expect( patch.headers ).toEqual( { 'If-Match': '"v3"' } );
		expect( patch.data ).toEqual( { images: [ 9, 8 ] } );
	} );

	test( 'edits a translation in the language switcher', async () => {
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
				return Promise.resolve( ok( empty() ) );
			}
			if ( method === 'PATCH' ) {
				return Promise.resolve( ok( product() ) );
			}
			return Promise.resolve(
				ok(
					product( {
						language: 'en',
						translations: {
							fr: {
								id: null,
								name: '',
								short_description: '',
								description: '',
								slug: '',
								variations: [],
							},
						},
					} ),
					{ ETag: '"v3"' }
				)
			);
		} );
		render( <Products param="41" /> );

		await userEvent.type(
			await screen.findByLabelText( 'Translated name' ),
			'Vieille carte'
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save product' } )
		);

		const patch = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'PATCH'
		)[ 0 ];
		expect( patch.data.translations.fr.name ).toBe( 'Vieille carte' );
		expect( Object.keys( patch.data ) ).toEqual( [ 'translations' ] );
	} );

	test( "saves stock with the product's ETag", async () => {
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
				return Promise.resolve( ok( empty() ) );
			}
			if ( method === 'PATCH' ) {
				return Promise.resolve( ok( product() ) );
			}
			return Promise.resolve( ok( product(), { ETag: '"v3"' } ) );
		} );
		render( <Products param="41" /> );

		const quantity = await screen.findByLabelText( 'Quantity' );
		await userEvent.clear( quantity );
		await userEvent.type( quantity, '8' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save stock' } )
		);

		const patch = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'PATCH'
		)[ 0 ];
		expect( patch.path ).toContain( '/mercatus/v1/me/offers/7/inventory' );
		expect( patch.headers ).toEqual( { 'If-Match': '"v3"' } );
		expect( patch.data ).toEqual( {
			items: [ { variation_id: 0, manage_stock: true, quantity: '8' } ],
		} );
	} );
} );
