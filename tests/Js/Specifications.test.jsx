/**
 * A product's specifications in its form (CTL-36 to CTL-39).
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from '@wordpress/element';
import { describe, expect, test, vi } from 'vitest';
import apiFetch from '@wordpress/api-fetch';
import Specifications, {
	specificationChanges,
	specificationValues,
} from '../../ui/src/components/Specifications';
import { ok } from './fixtures';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const schema = {
	category_id: 7,
	attributes: [
		{
			id: 3,
			slug: 'chest',
			name: 'Chest',
			type: 'number',
			unit: 'cm',
			required: true,
			is_filterable: true,
			multiple: false,
			open: false,
			values: [],
			values_complete: true,
		},
		{
			id: 4,
			slug: 'waterproof',
			name: 'Waterproof',
			type: 'boolean',
			unit: '',
			required: false,
			is_filterable: true,
			multiple: false,
			open: false,
			values: [
				{ id: 41, slug: 'yes', name: 'Yes' },
				{ id: 42, slug: 'no', name: 'No' },
			],
			values_complete: true,
		},
	],
};

/**
 * The section with its own state, reporting each change.
 *
 * @param {Object}                  props          Props.
 * @param {Object}                  props.initial  Starting values.
 * @param {(value: Object) => void} props.onChange Spy.
 * @param {?Object}                 props.error    The last save's error.
 * @return {Element} The section.
 */
function Form( { initial, onChange, error = null } ) {
	const [ value, setValue ] = useState( initial );

	return (
		<Specifications
			categories={ [ 7 ] }
			value={ value }
			onChange={ ( next ) => {
				setValue( next );
				onChange( next );
			} }
			error={ error }
		/>
	);
}

describe( 'Specifications', () => {
	test( 'a change sends only the attributes that changed, and null for one removed', () => {
		const before = specificationValues( [
			{
				attribute_id: 3,
				values: [],
				number: '96',
			},
			{
				attribute_id: 5,
				values: [ { id: 51, slug: 'cotton', name: 'Cotton' } ],
				number: null,
			},
		] );

		expect(
			specificationChanges( before, {
				5: { values: [ { id: 51, name: 'Cotton' }, { name: 'Silk' } ] },
				6: { number: '2.5' },
			} )
		).toEqual( { 3: null, 5: [ 51, 'Silk' ], 6: '2.5' } );
	} );

	test( 'shows the categories’ attributes by type, the required ones marked', async () => {
		apiFetch.mockImplementation( () => Promise.resolve( ok( schema ) ) );
		const changed = vi.fn();
		render( <Form initial={ {} } onChange={ changed } /> );

		await userEvent.type(
			await screen.findByLabelText( 'Chest (cm) (required)' ),
			'96'
		);
		await userEvent.selectOptions(
			screen.getByLabelText( 'Waterproof' ),
			'41'
		);

		expect( changed ).toHaveBeenLastCalledWith( {
			3: { number: '96' },
			4: { values: [ { id: 41, name: 'Yes' } ] },
		} );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toContain(
			'/mercatus/v1/catalog/categories/7/schema'
		);
	} );

	test( 'lists values left from other categories, and what publishing needs', async () => {
		apiFetch.mockImplementation( () => Promise.resolve( ok( schema ) ) );
		const changed = vi.fn();
		render(
			<Form
				initial={ { 9: { values: [ { id: 91, name: 'Linen' } ] } } }
				onChange={ changed }
				error={ {
					code: 'mercatus_product_specifications_missing',
					details: { attributes: [ 3 ] },
				} }
			/>
		);

		// The notice, and the live region that announces it.
		expect(
			( await screen.findAllByText( 'Publishing needs: Chest.' ) ).length
		).toBeGreaterThan( 0 );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Remove' } )
		);

		expect( changed ).toHaveBeenLastCalledWith( {} );
	} );
} );
