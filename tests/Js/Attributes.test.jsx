/**
 * The Attributes screen (CTL-33, CTL-37, CTL-38).
 */
import { render, screen, waitFor } from '@testing-library/react';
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

describe( 'Attributes screen', () => {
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
