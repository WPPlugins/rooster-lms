/**
 * SB-P: "Add several…" (paste a list; §2.2 step 3) — one name per line; a leading tab or two spaces = one level deeper;
 * bullets ("-", "*", "•") are dropped; up to `max_paste` lines (one batch, one Undo step). In type mode each level of
 * the list gets a type: chosen at once when only one may sit there, else asked once per level. Props {parent};
 * resolves {lines: [{name, depth, type_id}]} or null. Lazy chunk org-builder-paste.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Dialog, FieldBox, FieldGroup, Notice } from '../panels/ui';
import {
	childTypes,
	isTypeMode,
	limitOf,
	modelOf,
	nameOf,
	typeById,
	unitById,
} from '../panels/common';
import { byName } from '../collate';
import { kitClass } from '../../kit/chrome-kit';

/**
 * Parses a pasted list: [{name, depth}] (depth 0 = directly under the parent; a line never goes more than one level
 * deeper than the line above it), blank lines dropped, names trimmed to 190 characters.
 *
 * @param {string} text Text.
 * @return {Array<{name: string, depth: number}>} Lines.
 */
export function parsePaste( text ) {
	const out = [];
	let base = null;
	String( text || '' )
		.replace( /\r\n?/g, '\n' )
		.split( '\n' )
		.forEach( ( raw ) => {
			if ( ! raw.trim() ) {
				return;
			}
			const lead = /^[\t ]*/.exec( raw )[ 0 ];
			let indent = 0;
			let spaces = 0;
			for ( const ch of lead ) {
				if ( '\t' === ch ) {
					indent += 1 + Math.floor( spaces / 2 );
					spaces = 0;
				} else {
					spaces++;
				}
			}
			indent += Math.floor( spaces / 2 );
			if ( null === base ) {
				base = indent;
			}
			let depth = Math.max( 0, indent - base );
			const prev = out.length ? out[ out.length - 1 ].depth : -1;
			depth = Math.min( depth, prev + 1 );
			const name = raw
				.trim()
				.replace( /^([-*•·]|\d+[.)])\s+/u, '' )
				.trim()
				.slice( 0, 190 );
			if ( name ) {
				out.push( { name, depth } );
			}
		} );
	return out;
}

/**
 * The types each list level may take, level by level given the choices above (type mode): [[types of level 0], …].
 *
 * @param {Object}        model   Model.
 * @param {Object}        parent  The parent unit.
 * @param {number}        levels  Number of list levels.
 * @param {Array<string>} choices The chosen type ID per level ('' = none yet).
 * @return {Array<Array<Object>>} Options per level.
 */
export function levelOptions( model, parent, levels, choices ) {
	const out = [];
	let host = parent;
	for ( let d = 0; d < levels; d++ ) {
		const options = host ? childTypes( model, host ) : [];
		out.push( options );
		const pick =
			options.find(
				( t ) => String( t.id ) === String( choices[ d ] )
			) || ( 1 === options.length ? options[ 0 ] : null );
		host = pick ? { depth: 1, type_id: pick.id } : null;
	}
	return out;
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Object}   props.props   {parent}.
 * @param {Function} props.onClose ( {lines} | null ).
 * @return {Element} Dialog.
 */
export default function PasteDialog( { api, props, onClose } ) {
	const model = modelOf( api );
	const parent = unitById( model, props && props.parent );
	const [ text, setText ] = useState( '' );
	const [ choices, setChoices ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const max = limitOf( model, 'max_paste' );
	const maxDepth = Number( model.maxDepth ) || 6;
	const lines = useMemo( () => parsePaste( text ), [ text ] );
	const levels = lines.reduce( ( m, l ) => Math.max( m, l.depth + 1 ), 0 );
	const typed = isTypeMode( model );
	const options = typed ? levelOptions( model, parent, levels, choices ) : [];
	const where = nameOf( model, parent );
	const tooDeep = parent && Number( parent.depth ) + levels > maxDepth;

	const typeAt = ( d ) => {
		const list = options[ d ] || [];
		const pick = list.find(
			( t ) => String( t.id ) === String( choices[ d ] )
		);
		if ( pick ) {
			return pick.id;
		}
		return 1 === list.length ? list[ 0 ].id : 0;
	};

	const add = () => {
		if ( ! lines.length ) {
			setError( __( 'Paste or type at least one name.', 'rooster-lms' ) );
			return;
		}
		if ( lines.length > max ) {
			setError(
				sprintf(
					/* translators: %d: the most lines. */
					__( 'At most %d lines at a time.', 'rooster-lms' ),
					max
				)
			);
			return;
		}
		if ( tooDeep ) {
			setError(
				__(
					'The list goes deeper than the structure allows.',
					'rooster-lms'
				)
			);
			return;
		}
		if ( typed ) {
			for ( let d = 0; d < levels; d++ ) {
				if ( ! ( options[ d ] || [] ).length ) {
					setError(
						0 === d
							? __(
									'Nothing may be added here: its type holds no kinds of unit.',
									'rooster-lms'
							  )
							: __(
									"The units of one level of the list can't hold units: remove the deeper lines or choose another type.",
									'rooster-lms'
							  )
					);
					return;
				}
				if ( ! typeAt( d ) ) {
					setError(
						__(
							'Choose the type of each level of the list.',
							'rooster-lms'
						)
					);
					return;
				}
			}
		}
		onClose( {
			lines: lines.map( ( l ) => ( {
				...l,
				type_id: typed ? Number( typeAt( l.depth ) ) : 0,
			} ) ),
		} );
	};

	return (
		<Dialog
			title={ sprintf(
				/* translators: %s: a unit's name. */
				__( 'Add several units under %s', 'rooster-lms' ),
				where
			) }
			onClose={ onClose }
			size="wide"
			footer={
				<>
					<Button variant="outline" onClick={ () => onClose( null ) }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! lines.length }
						onClick={ add }
					>
						{ lines.length
							? sprintf(
									/* translators: %d: number of units. */
									_n(
										'Add %d unit',
										'Add %d units',
										lines.length,
										'rooster-lms'
									),
									lines.length
							  )
							: __( 'Add', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<FieldBox
				label={ __( 'One name per line', 'rooster-lms' ) }
				htmlFor="rl-obp-paste-text"
				help={ sprintf(
					/* translators: %d: the most lines. */
					__(
						'Start a line with a tab or two spaces to put it inside the line above. Up to %d lines; one Undo takes them all back.',
						'rooster-lms'
					),
					max
				) }
				helpId="rl-obp-paste-help"
			>
				<textarea
					id="rl-obp-paste-text"
					className={ kitClass(
						'rooster-lms-textarea rl-obp-paste__text'
					) }
					rows={ 10 }
					value={ text }
					aria-describedby="rl-obp-paste-help"
					onChange={ ( e ) => {
						setText( e.target.value );
						setError( '' );
					} }
					onKeyDown={ ( e ) => {
						// Tab at the start of a line (or in its leading indent) = one level deeper; anywhere else it leaves
						// the field as usual (Shift+Tab always does).
						const el = e.target;
						const start = el.selectionStart;
						const before = text.slice(
							text.lastIndexOf( '\n', start - 1 ) + 1,
							start
						);
						if (
							'Tab' === e.key &&
							! e.shiftKey &&
							! e.ctrlKey &&
							! e.altKey &&
							text &&
							/^[\t ]*$/.test( before )
						) {
							e.preventDefault();
							const next =
								text.slice( 0, start ) +
								'\t' +
								text.slice( el.selectionEnd );
							setText( next );
							window.requestAnimationFrame( () => {
								el.selectionStart = start + 1;
								el.selectionEnd = start + 1;
							} );
						}
					} }
				/>
			</FieldBox>
			{ typed && levels > 0 && (
				<div className="rl-obp-paste__types">
					{ options.map( ( list, d ) =>
						list.length > 1 ? (
							<FieldBox
								key={ d }
								label={ sprintf(
									/* translators: %d: a level of the pasted list, from 1. */
									__(
										'Type of the lines at level %d',
										'rooster-lms'
									),
									d + 1
								) }
								htmlFor={ 'rl-obp-paste-type-' + d }
							>
								<select
									id={ 'rl-obp-paste-type-' + d }
									className={ kitClass(
										'rooster-lms-select'
									) }
									value={ String( choices[ d ] || '' ) }
									onChange={ ( e ) => {
										const next = choices.slice( 0, d );
										next[ d ] = e.target.value;
										setChoices( next );
									} }
								>
									<option value="">
										{ __( 'Choose a type', 'rooster-lms' ) }
									</option>
									{ byName(
										list,
										( t ) => t.singular,
										model
									).map( ( t ) => (
										<option
											key={ t.id }
											value={ String( t.id ) }
										>
											{ t.singular }
										</option>
									) ) }
								</select>
							</FieldBox>
						) : null
					) }
				</div>
			) }
			{ lines.length > 0 && (
				<div className="rl-obp-paste__preview">
					<FieldGroup
						bare
						label={ sprintf(
							/* translators: %d: number of units. */
							_n(
								'Preview: %d unit',
								'Preview: %d units',
								lines.length,
								'rooster-lms'
							),
							lines.length
						) }
					>
						<ul className="rl-obp-paste__list" aria-live="polite">
							{ lines.slice( 0, max ).map( ( l, i ) => {
								const type = typed
									? typeById( model, typeAt( l.depth ) )
									: null;
								return (
									<li
										key={ i }
										style={ {
											paddingInlineStart:
												l.depth * 18 + 'px',
										} }
									>
										<span>{ l.name }</span>
										{ type && (
											<span className="rl-obp-muted">
												{ ' · ' + type.singular }
											</span>
										) }
									</li>
								);
							} ) }
						</ul>
						{ lines.length > max && (
							<Notice tone="warning">
								{ sprintf(
									/* translators: 1: number of lines; 2: the most lines. */
									__(
										'%1$d lines: at most %2$d at a time.',
										'rooster-lms'
									),
									lines.length,
									max
								) }
							</Notice>
						) }
					</FieldGroup>
				</div>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</Dialog>
	);
}
