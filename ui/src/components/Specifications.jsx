/**
 * A product's specifications (CTL-36 to CTL-39): the attributes its categories' schemas allow, each by its
 * type, with the required ones marked. Values left from categories the product is no longer in are listed so
 * the vendor can remove them.
 */
import {
	Button,
	FormTokenField,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../api';

/**
 * The form's values from a product's specifications.
 *
 * @param {Object[]} specifications As the API returns them.
 * @return {Object<string, Object>} By attribute ID: `{ values }` (id and name each) or `{ number }`.
 */
export function specificationValues( specifications ) {
	return Object.fromEntries(
		( specifications ?? [] ).map( ( entry ) => [
			String( entry.attribute_id ),
			entry.number !== null
				? { number: entry.number }
				: {
						values: entry.values.map( ( { id, name } ) => ( {
							id,
							name,
						} ) ),
					},
		] )
	);
}

/**
 * The specifications a change sends: each attribute that changed, and null for one removed. A value the vendor
 * typed goes by its name.
 *
 * @param {Object<string, Object>} before Values the form started with.
 * @param {Object<string, Object>} after  Current values.
 * @return {Object<string, (number|string|Array<number|string>|null)>} By attribute ID.
 */
export function specificationChanges( before, after ) {
	const changes = {};
	new Set( [ ...Object.keys( before ), ...Object.keys( after ) ] ).forEach(
		( id ) => {
			const value = after[ id ];
			if ( JSON.stringify( before[ id ] ) === JSON.stringify( value ) ) {
				return;
			}
			if ( ! value ) {
				changes[ id ] = null;
			} else if ( 'number' in value ) {
				changes[ id ] = value.number === '' ? null : value.number;
			} else {
				const items = value.values.map(
					( item ) => item.id ?? item.name
				);
				changes[ id ] = items.length === 0 ? null : items;
			}
		}
	);

	return changes;
}

/**
 * The union of the schemas of the product's categories: an attribute is required when any requires it.
 *
 * @param {number[]} categories Category IDs.
 * @return {{attributes: Object[], loading: boolean, error: ?Error}} The schema.
 */
function useSchema( categories ) {
	const key = JSON.stringify( categories );
	const [ state, setState ] = useState( {
		attributes: [],
		loading: false,
		error: null,
	} );

	useEffect( () => {
		const ids = JSON.parse( key );
		if ( ids.length === 0 ) {
			setState( { attributes: [], loading: false, error: null } );
			return undefined;
		}
		let current = true;
		setState( ( previous ) => ( { ...previous, loading: true } ) );
		Promise.all(
			ids.map( ( id ) => request( `/catalog/categories/${ id }/schema` ) )
		)
			.then( ( responses ) => {
				const merged = new Map();
				responses.forEach( ( { data } ) =>
					( data.attributes ?? [] ).forEach( ( attribute ) => {
						const seen = merged.get( attribute.id );
						merged.set(
							attribute.id,
							seen
								? {
										...seen,
										required:
											seen.required || attribute.required,
									}
								: attribute
						);
					} )
				);
				if ( current ) {
					setState( {
						attributes: [ ...merged.values() ],
						loading: false,
						error: null,
					} );
				}
			} )
			.catch( ( error ) => {
				if ( current ) {
					setState( { attributes: [], loading: false, error } );
				}
			} );

		return () => {
			current = false;
		};
	}, [ key ] );

	return state;
}

/**
 * The label of an attribute's field.
 *
 * @param {Object} attribute Attribute from a schema.
 * @return {string} Its label.
 */
function labelOf( attribute ) {
	const name = attribute.unit
		? sprintf(
				/* translators: 1: attribute name, 2: its unit, such as cm. */
				__( '%1$s (%2$s)', 'mercatus' ),
				attribute.name,
				attribute.unit
			)
		: attribute.name;

	return attribute.required
		? sprintf(
				/* translators: %s: attribute name. */
				__( '%s (required)', 'mercatus' ),
				name
			)
		: name;
}

/**
 * A select's or multi-select's values, with the vendor's own when it takes new ones.
 *
 * @param {Object}                   props           Props.
 * @param {Object}                   props.attribute Attribute from a schema.
 * @param {?Object}                  props.value     Its value: `{ values }`.
 * @param {(value: ?Object) => void} props.onChange  Called with the new value, or null.
 * @return {Element} The field.
 */
function ValuesField( { attribute, value, onChange } ) {
	const [ found, setFound ] = useState( [] );
	const chosen = value?.values ?? [];
	const known = [ ...attribute.values, ...found, ...chosen ];
	const lookup = ( name ) =>
		known.find(
			( item ) =>
				item.id && item.name.toLowerCase() === name.trim().toLowerCase()
		);
	const search = async ( text ) => {
		if ( attribute.values_complete || text.trim() === '' ) {
			return;
		}
		try {
			const { data } = await request(
				`/catalog/attributes/${ attribute.id }/terms`,
				{ query: { search: text.trim(), per_page: 20 } }
			);
			setFound( data.items );
		} catch {
			// Keep the suggestions already shown.
		}
	};

	return (
		<FormTokenField
			label={ labelOf( attribute ) }
			value={ chosen.map( ( item ) => item.name ) }
			suggestions={ [
				...new Set(
					[ ...attribute.values, ...found ].map(
						( item ) => item.name
					)
				),
			] }
			maxLength={ attribute.multiple ? undefined : 1 }
			onInputChange={ search }
			__experimentalValidateInput={ ( name ) =>
				attribute.open || !! lookup( name )
			}
			onChange={ ( tokens ) => {
				const values = tokens
					.map( ( token ) =>
						typeof token === 'string' ? token : token.value
					)
					.map( ( name ) => {
						const item = lookup( name );

						return item
							? { id: item.id, name: item.name }
							: { name: name.trim() };
					} );
				onChange( values.length > 0 ? { values } : null );
			} }
			__experimentalShowHowTo={ attribute.open }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);
}

/**
 * One attribute's field, by its type.
 *
 * @param {Object}                   props           Props.
 * @param {Object}                   props.attribute Attribute from a schema.
 * @param {?Object}                  props.value     Its value.
 * @param {(value: ?Object) => void} props.onChange  Called with the new value, or null.
 * @return {Element} The field.
 */
function Field( { attribute, value, onChange } ) {
	if ( attribute.type === 'number' ) {
		return (
			<TextControl
				label={ labelOf( attribute ) }
				inputMode="decimal"
				value={ value?.number ?? '' }
				onChange={ ( number ) =>
					onChange( number === '' ? null : { number } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
		);
	}
	if ( attribute.type === 'boolean' ) {
		return (
			<SelectControl
				label={ labelOf( attribute ) }
				value={ String( value?.values?.[ 0 ]?.id ?? '' ) }
				options={ [
					{ value: '', label: __( '—', 'mercatus' ) },
					...attribute.values.map( ( item ) => ( {
						value: String( item.id ),
						label: item.name,
					} ) ),
				] }
				onChange={ ( id ) => {
					const item = attribute.values.find(
						( candidate ) => String( candidate.id ) === id
					);
					onChange(
						item
							? { values: [ { id: item.id, name: item.name } ] }
							: null
					);
				} }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
		);
	}

	return (
		<ValuesField
			attribute={ attribute }
			value={ value }
			onChange={ onChange }
		/>
	);
}

/**
 * A value as text.
 *
 * @param {Object} value `{ values }` or `{ number }`.
 * @return {string} Its text.
 */
function describe( value ) {
	return 'number' in value
		? value.number
		: value.values.map( ( item ) => item.name ).join( ', ' );
}

/**
 * The section.
 *
 * @param {Object}                                  props            Props.
 * @param {number[]}                                props.categories The product's categories.
 * @param {Object<string, Object>}                  props.value      Its values by attribute.
 * @param {(value: Object<string, Object>) => void} props.onChange   Called with the new values.
 * @param {?Object}                                 props.error      The last save's error.
 * @return {Element} The section.
 */
export default function Specifications( {
	categories,
	value,
	onChange,
	error,
} ) {
	const { attributes, loading, error: failure } = useSchema( categories );
	const set = ( id, next ) => {
		const rest = { ...value };
		delete rest[ id ];
		onChange( next ? { ...rest, [ id ]: next } : rest );
	};
	const known = new Set(
		attributes.map( ( attribute ) => String( attribute.id ) )
	);
	const leftover = loading
		? []
		: Object.keys( value ).filter( ( id ) => ! known.has( id ) );
	const missing =
		error?.code === 'mercatus_product_specifications_missing'
			? attributes.filter( ( attribute ) =>
					( error.details?.attributes ?? [] ).includes( attribute.id )
				)
			: [];

	return (
		<fieldset className="mercatus-fieldset">
			<legend>{ __( 'Specifications', 'mercatus' ) }</legend>
			{ categories.length === 0 && (
				<p className="mercatus-muted">
					{ __(
						'Choose categories to see the specifications buyers filter by.',
						'mercatus'
					) }
				</p>
			) }
			{ loading && <Spinner /> }
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure.message }
				</Notice>
			) }
			{ missing.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: attribute names, separated by commas. */
						__( 'Publishing needs: %s.', 'mercatus' ),
						missing
							.map( ( attribute ) => attribute.name )
							.join( ', ' )
					) }
				</Notice>
			) }
			{ categories.length > 0 &&
				! loading &&
				! failure &&
				attributes.length === 0 && (
					<p className="mercatus-muted">
						{ __(
							'These categories have no specifications.',
							'mercatus'
						) }
					</p>
				) }
			{ attributes
				.filter( ( attribute ) => ! attribute.linked )
				.map( ( attribute ) => (
					<Field
						key={ attribute.id }
						attribute={ attribute }
						value={ value[ String( attribute.id ) ] }
						onChange={ ( next ) =>
							set( String( attribute.id ), next )
						}
					/>
				) ) }
			{ leftover.length > 0 && (
				<div className="mercatus-leftover">
					<p className="mercatus-muted">
						{ __(
							'These values come from categories the product is no longer in, and no filter shows them:',
							'mercatus'
						) }
					</p>
					<ul>
						{ leftover.map( ( id ) => (
							<li key={ id }>
								{ describe( value[ id ] ) }{ ' ' }
								<Button
									variant="link"
									isDestructive
									onClick={ () => set( id, null ) }
								>
									{ __( 'Remove', 'mercatus' ) }
								</Button>
							</li>
						) ) }
					</ul>
				</div>
			) }
		</fieldset>
	);
}
