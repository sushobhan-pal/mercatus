/**
 * Attributes (CTL-31, CTL-33, CTL-37, CTL-38): the specifications buyers filter by, their values, and the
 * attributes each category's branch allows or requires. For administrators, and managers holding
 * attributes.manage.
 */
import {
	Button,
	CheckboxControl,
	ComboboxControl,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../api';
import CategoryPicker from '../components/CategoryPicker';
import useResource from '../components/useResource';
import { Empty, ErrorState, Loading } from '../components/ScreenState';

/**
 * Labels for the attribute types.
 *
 * @return {Object<string, string>} Label by type.
 */
export function typeLabels() {
	return {
		select: __( 'One value from a list', 'mercatus' ),
		multiselect: __( 'Several values from a list', 'mercatus' ),
		number: __( 'A number', 'mercatus' ),
		boolean: __( 'Yes or no', 'mercatus' ),
	};
}

/**
 * Shows what happened.
 *
 * @param {Object}     props          Props.
 * @param {?Object}    props.result   `{ ok }` or `{ error }`.
 * @param {() => void} props.onRemove Clears it.
 * @return {?Element} The notice.
 */
function Result( { result, onRemove } ) {
	if ( result?.ok ) {
		return (
			<Notice status="success" onRemove={ onRemove }>
				{ __( 'Saved.', 'mercatus' ) }
			</Notice>
		);
	}

	return result?.error ? (
		<Notice status="error" onRemove={ onRemove }>
			{ result.error.message }
		</Notice>
	) : null;
}

/**
 * A new attribute's fields.
 *
 * @param {Object}                            props       Props.
 * @param {(fields: Object) => Promise<void>} props.onAdd Creates it.
 * @return {Element} The form.
 */
function NewAttribute( { onAdd } ) {
	const empty = { name: '', type: 'select', unit: '', is_filterable: true };
	const [ fields, setFields ] = useState( empty );
	const labels = typeLabels();

	return (
		<form
			className="mercatus-fieldset"
			onSubmit={ async ( event ) => {
				event.preventDefault();
				await onAdd( {
					name: fields.name.trim(),
					type: fields.type,
					is_filterable: fields.is_filterable,
					...( fields.type === 'number'
						? { unit: fields.unit.trim() }
						: {} ),
				} );
				setFields( empty );
			} }
		>
			<h2>{ __( 'Add an attribute', 'mercatus' ) }</h2>
			<TextControl
				label={ __( 'Name', 'mercatus' ) }
				value={ fields.name }
				maxLength={ 100 }
				onChange={ ( name ) => setFields( { ...fields, name } ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<SelectControl
				label={ __( 'Type', 'mercatus' ) }
				help={ __( 'It can’t change later.', 'mercatus' ) }
				value={ fields.type }
				options={ Object.entries( labels ).map(
					( [ value, label ] ) => ( {
						value,
						label,
					} )
				) }
				onChange={ ( type ) => setFields( { ...fields, type } ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ fields.type === 'number' && (
				<TextControl
					label={ __( 'Unit, such as cm or kg', 'mercatus' ) }
					value={ fields.unit }
					maxLength={ 20 }
					onChange={ ( unit ) => setFields( { ...fields, unit } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			) }
			<CheckboxControl
				label={ __( 'Buyers filter by it', 'mercatus' ) }
				checked={ fields.is_filterable }
				onChange={ ( checked ) =>
					setFields( { ...fields, is_filterable: checked } )
				}
				__nextHasNoMarginBottom
			/>
			<Button
				variant="primary"
				type="submit"
				disabled={ fields.name.trim() === '' }
			>
				{ __( 'Add attribute', 'mercatus' ) }
			</Button>
		</form>
	);
}

/**
 * Renames a value, or an attribute, with its ETag. With a multilingual plugin, it names it in the site's other
 * languages too, with the language switcher the product form has (CTL-45); a linked attribute keeps the name
 * WooCommerce gives it, and only takes those.
 *
 * @param {Object}                  props            Props.
 * @param {string}                  props.title      Title.
 * @param {string}                  props.path       The resource's path.
 * @param {string}                  props.name       Its current name.
 * @param {boolean}                 [props.nameLock] Whether the name itself stays as it is.
 * @param {() => void}              props.onClose    Closes it.
 * @param {(error: ?Error) => void} props.onDone     Called when it's saved or refused.
 * @return {Element} The modal.
 */
function RenameModal( {
	title,
	path,
	name,
	nameLock = false,
	onClose,
	onDone,
} ) {
	const [ value, setValue ] = useState( name );
	const [ names, setNames ] = useState( null );
	const [ language, setLanguage ] = useState( '' );
	useEffect( () => {
		let current = true;
		// Its names in the other languages; without them, it's a plain rename.
		request( path )
			.then( ( { data } ) => {
				if ( current && data?.i18n ) {
					setNames( data.i18n );
					setLanguage( Object.keys( data.i18n )[ 0 ] ?? '' );
				}
			} )
			.catch( () => {} );
		return () => {
			current = false;
		};
	}, [ path ] );
	const languages = Object.keys( names ?? {} );

	return (
		<Modal title={ title } onRequestClose={ onClose }>
			<TextControl
				label={ __( 'Name', 'mercatus' ) }
				value={ value }
				maxLength={ 100 }
				disabled={ nameLock }
				onChange={ setValue }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ languages.length > 0 && (
				<fieldset className="mercatus-fieldset">
					<legend>{ __( 'Translations', 'mercatus' ) }</legend>
					<SelectControl
						label={ __( 'Language', 'mercatus' ) }
						value={ language }
						options={ languages.map( ( code ) => ( {
							value: code,
							label: code.toUpperCase(),
						} ) ) }
						onChange={ setLanguage }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __( 'Translated name', 'mercatus' ) }
						help={ __(
							'Left empty, buyers reading this language see the name above.',
							'mercatus'
						) }
						value={ names[ language ] ?? '' }
						maxLength={ 100 }
						onChange={ ( text ) =>
							setNames( { ...names, [ language ]: text } )
						}
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</fieldset>
			) }
			<div className="mercatus-actions">
				<Button
					variant="primary"
					disabled={ value.trim() === '' }
					onClick={ async () => {
						try {
							const { etag } = await request( path );
							await request( path, {
								method: 'PATCH',
								data: {
									...( nameLock
										? {}
										: { name: value.trim() } ),
									...( names
										? {
												i18n: Object.fromEntries(
													Object.entries( names ).map(
														( [ code, text ] ) => [
															code,
															text.trim(),
														]
													)
												),
											}
										: {} ),
								},
								ifMatch: etag,
							} );
							onDone( null );
						} catch ( failure ) {
							onDone( failure );
						}
					} }
				>
					{ __( 'Save', 'mercatus' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'mercatus' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Merges a value into another of the same attribute.
 *
 * @param {Object}                  props           Props.
 * @param {Object}                  props.attribute Attribute.
 * @param {Object}                  props.value     The value merged away.
 * @param {Object[]}                props.values    Values it may become.
 * @param {() => void}              props.onClose   Closes it.
 * @param {(error: ?Error) => void} props.onDone    Called when it's merged or refused.
 * @return {Element} The modal.
 */
function MergeModal( { attribute, value, values, onClose, onDone } ) {
	const others = values.filter( ( other ) => other.id !== value.id );
	const [ into, setInto ] = useState( String( others[ 0 ]?.id ?? '' ) );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: value name. */
				__( 'Merge “%s”', 'mercatus' ),
				value.name
			) }
			onRequestClose={ onClose }
		>
			<SelectControl
				label={ __( 'Into', 'mercatus' ) }
				help={ __(
					'Products with this value get the other one instead, and this value is deleted.',
					'mercatus'
				) }
				value={ into }
				options={ others.map( ( other ) => ( {
					value: String( other.id ),
					label: other.name,
				} ) ) }
				onChange={ setInto }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<div className="mercatus-actions">
				<Button
					variant="primary"
					disabled={ into === '' }
					onClick={ async () => {
						try {
							await request(
								`/attributes/${ attribute.id }/values/${ value.id }/merge`,
								{
									method: 'POST',
									data: { into: Number( into ) },
								}
							);
							onDone( null );
						} catch ( failure ) {
							onDone( failure );
						}
					} }
				>
					{ __( 'Merge', 'mercatus' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'mercatus' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * An attribute's values: renaming, merging and deleting them, and adding new ones to a list that takes them.
 *
 * @param {Object}     props           Props.
 * @param {Object}     props.attribute Attribute.
 * @param {() => void} props.onClose   Closes the panel.
 * @return {Element} The panel.
 */
function AttributeValues( { attribute, onClose } ) {
	const [ search, setSearch ] = useState( '' );
	const [ cursor, setCursor ] = useState( null );
	const [ name, setName ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ result, setResult ] = useState( null );
	const open = [ 'select', 'multiselect' ].includes( attribute.type );
	const path = `/attributes/${ attribute.id }/values`;
	const { data, error, loading, reload } = useResource( path, {
		...( search ? { search } : {} ),
		...( cursor ? { cursor } : {} ),
	} );
	const done = async ( failure ) => {
		setEditing( null );
		setResult( failure ? { error: failure } : { ok: true } );
		await reload();
	};

	return (
		<section className="mercatus-fieldset">
			<h2>
				{ sprintf(
					/* translators: %s: attribute name. */
					__( 'Values of %s', 'mercatus' ),
					attribute.name
				) }
			</h2>
			<Button variant="link" onClick={ onClose }>
				{ __( 'Close', 'mercatus' ) }
			</Button>
			<Result result={ result } onRemove={ () => setResult( null ) } />
			<TextControl
				label={ __( 'Find values starting with', 'mercatus' ) }
				value={ search }
				onChange={ ( text ) => {
					setSearch( text );
					setCursor( null );
				} }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ loading && <Loading /> }
			{ error && <ErrorState error={ error } onRetry={ reload } /> }
			{ data && data.items.length === 0 && (
				<p className="mercatus-muted">
					{ __( 'No values yet.', 'mercatus' ) }
				</p>
			) }
			{ data && data.items.length > 0 && (
				<table className="mercatus-table">
					<thead>
						<tr>
							<th>{ __( 'Value', 'mercatus' ) }</th>
							<th>{ __( 'Added by', 'mercatus' ) }</th>
							<th>{ __( 'Actions', 'mercatus' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ data.items.map( ( value ) => (
							<tr key={ value.id }>
								<td>{ value.name }</td>
								<td>
									{ value.added_by_vendor_id > 0
										? sprintf(
												/* translators: %d: vendor ID. */
												__( 'Vendor #%d', 'mercatus' ),
												value.added_by_vendor_id
											)
										: __( 'The marketplace', 'mercatus' ) }
								</td>
								<td className="mercatus-actions">
									<Button
										variant="secondary"
										onClick={ () =>
											setEditing( {
												action: 'rename',
												value,
											} )
										}
									>
										{ __( 'Rename', 'mercatus' ) }
									</Button>
									{ open && (
										<Button
											variant="secondary"
											onClick={ () =>
												setEditing( {
													action: 'merge',
													value,
												} )
											}
										>
											{ __( 'Merge', 'mercatus' ) }
										</Button>
									) }
									{ open && (
										<Button
											variant="secondary"
											isDestructive
											onClick={ async () => {
												try {
													await request(
														`${ path }/${ value.id }`,
														{ method: 'DELETE' }
													);
													await done( null );
												} catch ( failure ) {
													await done( failure );
												}
											} }
										>
											{ __( 'Delete', 'mercatus' ) }
										</Button>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ data?.has_more && (
				<Button
					variant="secondary"
					onClick={ () => setCursor( data.next_cursor ) }
				>
					{ __( 'Next page', 'mercatus' ) }
				</Button>
			) }
			{ open && (
				<form
					onSubmit={ async ( event ) => {
						event.preventDefault();
						try {
							await request( path, {
								method: 'POST',
								data: { name: name.trim() },
							} );
							setName( '' );
							await done( null );
						} catch ( failure ) {
							await done( failure );
						}
					} }
				>
					<TextControl
						label={ __( 'New value', 'mercatus' ) }
						value={ name }
						maxLength={ 100 }
						onChange={ setName }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button
						variant="primary"
						type="submit"
						disabled={ name.trim() === '' }
					>
						{ __( 'Add value', 'mercatus' ) }
					</Button>
				</form>
			) }
			{ editing?.action === 'rename' && (
				<RenameModal
					title={ __( 'Rename value', 'mercatus' ) }
					path={ `${ path }/${ editing.value.id }` }
					name={ editing.value.name }
					onClose={ () => setEditing( null ) }
					onDone={ done }
				/>
			) }
			{ editing?.action === 'merge' && (
				<MergeModal
					attribute={ attribute }
					value={ editing.value }
					values={ data?.items ?? [] }
					onClose={ () => setEditing( null ) }
					onDone={ done }
				/>
			) }
		</section>
	);
}

/**
 * The attributes a category's own map allows or requires; the map applies to the whole branch. It's saved
 * whole, with the category's ETag, so it can be changed only once it's loaded: a change made before would be
 * replaced by the map as stored.
 *
 * @return {Element} The panel.
 */
function CategoryMap() {
	const [ category, setCategory ] = useState( null );
	const [ entries, setEntries ] = useState( [] );
	const [ etag, setEtag ] = useState( null );
	const [ loaded, setLoaded ] = useState( null );
	const [ query, setQuery ] = useState( '' );
	const [ choices, setChoices ] = useState( [] );
	const [ result, setResult ] = useState( null );

	useEffect( () => {
		setLoaded( null );
		if ( ! category ) {
			setEntries( [] );
			return undefined;
		}
		let current = true;
		request( `/categories/${ category }/attributes` )
			.then( ( response ) => {
				if ( current ) {
					setEntries( response.data.attributes );
					setEtag( response.etag );
					setLoaded( category );
				}
			} )
			.catch( ( failure ) => current && setResult( { error: failure } ) );

		return () => {
			current = false;
		};
	}, [ category ] );

	useEffect( () => {
		let current = true;
		request( '/attributes', {
			query: { per_page: 50, ...( query ? { search: query } : {} ) },
		} )
			.then(
				( response ) => current && setChoices( response.data.items )
			)
			.catch( () => {} );

		return () => {
			current = false;
		};
	}, [ query ] );

	const save = async () => {
		try {
			const response = await request(
				`/categories/${ category }/attributes`,
				{
					method: 'PUT',
					ifMatch: etag,
					data: {
						attributes: entries.map( ( entry, index ) => ( {
							attribute_id: entry.attribute_id,
							is_required: entry.is_required,
							sort_order: index,
						} ) ),
					},
				}
			);
			setEntries( response.data.attributes );
			setEtag( response.etag );
			setResult( { ok: true } );
		} catch ( failure ) {
			setResult( { error: failure } );
		}
	};
	const mapped = new Set( entries.map( ( entry ) => entry.attribute_id ) );

	return (
		<section className="mercatus-fieldset">
			<h2>{ __( 'Categories', 'mercatus' ) }</h2>
			<p className="mercatus-muted">
				{ __(
					'A category’s attributes apply to everything inside it too, and an attribute is required when any category above a product requires it.',
					'mercatus'
				) }
			</p>
			<CategoryPicker
				selected={ category ? [ category ] : [] }
				onChange={ ( ids ) => {
					setResult( null );
					setCategory(
						ids.find( ( id ) => id !== category ) ?? null
					);
				} }
			/>
			<Result result={ result } onRemove={ () => setResult( null ) } />
			{ category && loaded !== category && ! result?.error && (
				<Loading />
			) }
			{ category && loaded === category && (
				<>
					{ entries.length === 0 && (
						<p className="mercatus-muted">
							{ __(
								'No attributes on this category yet.',
								'mercatus'
							) }
						</p>
					) }
					<ul className="mercatus-map">
						{ entries.map( ( entry ) => (
							<li key={ entry.attribute_id }>
								<CheckboxControl
									label={ sprintf(
										/* translators: %s: attribute name. */
										__( '%s is required', 'mercatus' ),
										entry.name
									) }
									checked={ entry.is_required }
									onChange={ ( checked ) =>
										setEntries(
											entries.map( ( other ) =>
												other.attribute_id ===
												entry.attribute_id
													? {
															...other,
															is_required:
																checked,
														}
													: other
											)
										)
									}
									__nextHasNoMarginBottom
								/>
								<Button
									variant="link"
									isDestructive
									onClick={ () =>
										setEntries(
											entries.filter(
												( other ) =>
													other.attribute_id !==
													entry.attribute_id
											)
										)
									}
								>
									{ sprintf(
										/* translators: %s: attribute name. */
										__( 'Remove %s', 'mercatus' ),
										entry.name
									) }
								</Button>
							</li>
						) ) }
					</ul>
					<ComboboxControl
						label={ __( 'Add an attribute', 'mercatus' ) }
						value={ null }
						options={ choices
							.filter( ( choice ) => ! mapped.has( choice.id ) )
							.map( ( choice ) => ( {
								value: String( choice.id ),
								label: choice.name,
							} ) ) }
						onFilterValueChange={ setQuery }
						onChange={ ( id ) => {
							const choice = choices.find(
								( candidate ) => String( candidate.id ) === id
							);
							if ( choice ) {
								setEntries( [
									...entries,
									{
										attribute_id: choice.id,
										name: choice.name,
										type: choice.type,
										is_required: false,
									},
								] );
							}
						} }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button variant="primary" onClick={ save }>
						{ __( 'Save the category’s attributes', 'mercatus' ) }
					</Button>
				</>
			) }
		</section>
	);
}

/**
 * The screen.
 *
 * @return {Element} The screen.
 */
export default function Attributes() {
	const [ search, setSearch ] = useState( '' );
	const [ cursor, setCursor ] = useState( null );
	const [ open, setOpen ] = useState( null );
	const [ renaming, setRenaming ] = useState( null );
	const [ result, setResult ] = useState( null );
	const labels = typeLabels();
	const { data, error, loading, reload } = useResource( '/attributes', {
		...( search ? { search } : {} ),
		...( cursor ? { cursor } : {} ),
	} );
	const run = async ( work ) => {
		try {
			await work();
			setResult( { ok: true } );
		} catch ( failure ) {
			setResult( { error: failure } );
		}
		await reload();
	};

	return (
		<section>
			<h1>{ __( 'Attributes', 'mercatus' ) }</h1>
			<p className="mercatus-muted">
				{ __(
					'Specifications buyers filter by, such as Material or Screen size. Variations’ sizes and colours stay WooCommerce’s attributes.',
					'mercatus'
				) }
			</p>
			<Result result={ result } onRemove={ () => setResult( null ) } />
			<TextControl
				label={ __( 'Find attributes', 'mercatus' ) }
				value={ search }
				onChange={ ( text ) => {
					setSearch( text );
					setCursor( null );
				} }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ loading && <Loading /> }
			{ error && <ErrorState error={ error } onRetry={ reload } /> }
			{ data && data.items.length === 0 && (
				<Empty title={ __( 'No attributes yet', 'mercatus' ) }>
					<p>
						{ __(
							'Add the specifications your categories need, then choose which categories use them.',
							'mercatus'
						) }
					</p>
				</Empty>
			) }
			{ data && data.items.length > 0 && (
				<table className="mercatus-table">
					<thead>
						<tr>
							<th>{ __( 'Attribute', 'mercatus' ) }</th>
							<th>{ __( 'Type', 'mercatus' ) }</th>
							<th>{ __( 'Filter', 'mercatus' ) }</th>
							<th>{ __( 'Actions', 'mercatus' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ data.items.map( ( attribute ) => (
							<tr key={ attribute.id }>
								<td>
									{ attribute.unit
										? `${ attribute.name } (${ attribute.unit })`
										: attribute.name }
								</td>
								<td>
									{ labels[ attribute.type ] ??
										attribute.type }
								</td>
								<td>
									{ attribute.is_filterable
										? __( 'Yes', 'mercatus' )
										: __( 'No', 'mercatus' ) }
								</td>
								<td className="mercatus-actions">
									{ attribute.type !== 'number' && (
										<Button
											variant="secondary"
											onClick={ () =>
												setOpen( attribute )
											}
										>
											{ __( 'Values', 'mercatus' ) }
										</Button>
									) }
									{ ( attribute.linked_attribute_id === 0 ||
										attribute.i18n ) && (
										<Button
											variant="secondary"
											onClick={ () =>
												setRenaming( attribute )
											}
										>
											{ attribute.linked_attribute_id ===
											0
												? __( 'Rename', 'mercatus' )
												: __(
														'Translate',
														'mercatus'
													) }
										</Button>
									) }
									{ attribute.linked_attribute_id === 0 && (
										<Button
											variant="secondary"
											isDestructive
											onClick={ () =>
												run( () =>
													request(
														`/attributes/${ attribute.id }`,
														{ method: 'DELETE' }
													)
												)
											}
										>
											{ __( 'Delete', 'mercatus' ) }
										</Button>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ data?.has_more && (
				<Button
					variant="secondary"
					onClick={ () => setCursor( data.next_cursor ) }
				>
					{ __( 'Next page', 'mercatus' ) }
				</Button>
			) }
			{ open && (
				<AttributeValues
					attribute={ open }
					onClose={ () => setOpen( null ) }
				/>
			) }
			<NewAttribute
				onAdd={ ( fields ) =>
					run( () =>
						request( '/attributes', {
							method: 'POST',
							data: fields,
						} )
					)
				}
			/>
			<CategoryMap />
			{ renaming && (
				<RenameModal
					title={
						renaming.linked_attribute_id === 0
							? __( 'Rename attribute', 'mercatus' )
							: __( 'Translate attribute', 'mercatus' )
					}
					path={ `/attributes/${ renaming.id }` }
					name={ renaming.name }
					nameLock={ renaming.linked_attribute_id !== 0 }
					onClose={ () => setRenaming( null ) }
					onDone={ async ( failure ) => {
						setRenaming( null );
						setResult(
							failure ? { error: failure } : { ok: true }
						);
						await reload();
					} }
				/>
			) }
		</section>
	);
}
