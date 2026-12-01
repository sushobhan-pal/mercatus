/**
 * The Attributes screen (CTL-33, CTL-37, CTL-38).
 */
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, test, vi } from 'vitest';
import apiFetch from '@wordpress/api-fetch';
import Attributes from '../../ui/src/screens/Attributes';
import { ok } from './fixtures';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

/**
 * A page of items.
 *
 * @param {Object[]} items Items.
 * @return {Object} The page.
 */
function page( items = [] ) {
	return { items, per_page: 50, next_cursor: null, has_more: false };
}

const material = {
	id: 5,
	slug: 'material',
	name: 'Material',
	type: 'select',
	unit: '',
	is_filterable: true,
	linked_attribute_id: 0,
	sort_order: 0,
};

/**
 * Answers the screen's requests.
 *
 * @param {Object} [map] The category's map.
 */
function answer( map = { category_id: 7, attributes: [] } ) {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
			return Promise.resolve(
				ok(
					page( [
						{
							id: 7,
							name: 'Clothing',
							slug: 'clothing',
							parent_id: 0,
							depth: 0,
							has_children: false,
						},
					] )
				)
			);
		}
		if ( path.startsWith( '/mercatus/v1/categories/7/attributes' ) ) {
			return Promise.resolve(
				ok(
					method === 'PUT'
						? {
								category_id: 7,
								attributes: [
									{
										...map.attributes[ 0 ],
										is_required: true,
									},
								],
							}
						: map,
					{ ETag: method === 'PUT' ? '"v4"' : '"v3"' }
				)
			);
		}
		if ( method === 'POST' ) {
			return Promise.resolve( ok( material ) );
		}

		return Promise.resolve( ok( page( [ material ] ) ) );
	} );
}

/**
 * Answers the screen with one attribute on a multilingual site, and records its PATCH.
 *
 * @param {Object} attribute The attribute, with its i18n.
 */
function answerTranslated( attribute ) {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( path.startsWith( `/mercatus/v1/attributes/${ attribute.id }` ) ) {
			return Promise.resolve( ok( attribute, { ETag: '"v2"' } ) );
		}
		if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
			return Promise.resolve( ok( page() ) );
		}

		return Promise.resolve(
			ok( method === 'PATCH' ? attribute : page( [ attribute ] ) )
		);
	} );
}

/**
 * The PATCH the screen sent.
 *
 * @return {Promise<Object>} Its options.
 */
async function patched() {
	await waitFor( () =>
		expect(
			apiFetch.mock.calls.find(
				( [ options ] ) => options.method === 'PATCH'
			)
		).toBeTruthy()
	);

	return apiFetch.mock.calls.find(
		( [ options ] ) => options.method === 'PATCH'
	)[ 0 ];
}

describe( 'Attributes screen', () => {
	test( 'names an attribute in the site’s other languages', async () => {
		answerTranslated( { ...material, i18n: { fr: '' } } );
		render( <Attributes /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Rename' } )
		);
		expect( await screen.findByLabelText( 'Language' ) ).toHaveValue(
			'fr'
		);
		await userEvent.type(
			screen.getByLabelText( 'Translated name' ),
			'Matière'
		);
		await userEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		const patch = await patched();
		expect( patch.path ).toContain( '/mercatus/v1/attributes/5' );
		expect( patch.headers[ 'If-Match' ] ).toBe( '"v2"' );
		expect( patch.data ).toEqual( {
			name: 'Material',
			i18n: { fr: 'Matière' },
		} );
	} );

	test( 'translates a linked attribute, whose name WooCommerce keeps', async () => {
		answerTranslated( {
			...material,
			id: 6,
			name: 'Colour',
			type: 'multiselect',
			linked_attribute_id: 3,
			i18n: { fr: '' },
		} );
		render( <Attributes /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Translate' } )
		);
		expect(
			within( await screen.findByRole( 'dialog' ) ).getByLabelText(
				'Name'
			)
		).toBeDisabled();
		await userEvent.type(
			await screen.findByLabelText( 'Translated name' ),
			'Couleur'
		);
		await userEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		expect( ( await patched() ).data ).toEqual( {
			i18n: { fr: 'Couleur' },
		} );
	} );

	test( 'adds a number with its unit, which only numbers have', async () => {
		answer();
		render( <Attributes /> );

		await userEvent.type( await screen.findByLabelText( 'Name' ), 'Chest' );
		expect( screen.queryByLabelText( 'Unit, such as cm or kg' ) ).toBe(
			null
		);
		await userEvent.selectOptions(
			screen.getByLabelText( 'Type' ),
			'number'
		);
		await userEvent.type(
			screen.getByLabelText( 'Unit, such as cm or kg' ),
			'cm'
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Add attribute' } )
		);

		const post = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'POST'
		)[ 0 ];
		expect( post.path ).toContain( '/mercatus/v1/attributes' );
		expect( post.data ).toEqual( {
			name: 'Chest',
			type: 'number',
			is_filterable: true,
			unit: 'cm',
		} );
	} );

	test( 'changes a category’s attributes only once its map has loaded', async () => {
		let loadMap;
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.startsWith( '/mercatus/v1/catalog/categories' ) ) {
				return Promise.resolve(
					ok(
						page( [
							{
								id: 7,
								name: 'Clothing',
								slug: 'clothing',
								parent_id: 0,
								depth: 0,
								has_children: false,
							},
						] )
					)
				);
			}
			if ( path.startsWith( '/mercatus/v1/categories/7/attributes' ) ) {
				return new Promise( ( resolve ) => {
					loadMap = () =>
						resolve(
							ok(
								{
									category_id: 7,
									attributes: [
										{
											attribute_id: 5,
											name: 'Material',
											type: 'select',
											is_required: false,
											sort_order: 0,
										},
									],
								},
								{ ETag: '"v3"' }
							)
						);
				} );
			}

			return Promise.resolve( ok( page( [ material ] ) ) );
		} );
		render( <Attributes /> );

		await userEvent.click( await screen.findByLabelText( 'Clothing' ) );
		expect( screen.queryByLabelText( 'Add an attribute' ) ).toBe( null );
		expect(
			screen.queryByRole( 'button', {
				name: 'Save the category’s attributes',
			} )
		).toBe( null );

		loadMap();
		expect(
			await screen.findByLabelText( 'Material is required' )
		).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'Add an attribute' )
		).toBeInTheDocument();
	} );

	test( 'saves a category’s attributes whole, with its ETag', async () => {
		answer( {
			category_id: 7,
			attributes: [
				{
					attribute_id: 5,
					name: 'Material',
					type: 'select',
					is_required: false,
					sort_order: 0,
				},
			],
		} );
		render( <Attributes /> );

		await userEvent.click( await screen.findByLabelText( 'Clothing' ) );
		await userEvent.click(
			await screen.findByLabelText( 'Material is required' )
		);
		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'Save the category’s attributes',
			} )
		);

		await waitFor( () =>
			expect(
				apiFetch.mock.calls.find(
					( [ options ] ) => options.method === 'PUT'
				)
			).toBeTruthy()
		);
		const put = apiFetch.mock.calls.find(
			( [ options ] ) => options.method === 'PUT'
		)[ 0 ];
		expect( put.path ).toContain( '/mercatus/v1/categories/7/attributes' );
		expect( put.headers[ 'If-Match' ] ).toBe( '"v3"' );
		expect( put.data ).toEqual( {
			attributes: [
				{ attribute_id: 5, is_required: true, sort_order: 0 },
			],
		} );
	} );
} );
