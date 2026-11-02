/**
 * Settings › Course page (lazy chunk course-builder-settings-access; W2 cb2): the template the course page uses — its
 * category's (else ours), ours, an Elementor template, a theme template, or a template key typed by hand.
 */
import { __, sprintf } from '@wordpress/i18n';
import { SelectField } from '../../kit/select-field';
import { TextInput } from '../../kit/fields';
import { Loaded } from './parts';
import { coursePath, saveGroup, useSection, withRevs } from './store';

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Page( { api } ) {
	const state = useSection( api, 'page' );
	const save = ( value, old ) =>
		saveGroup( api, {
			label: __( 'Change the course page template', 'rooster-lms' ),
			path: coursePath( api, '/details' ),
			data: { page_template: value },
			old: { page_template: old },
			group: 'page_template',
			revs: state.data && state.data.revs,
			set: ( x ) =>
				state.patch( ( s ) => ( { ...s, template: x.page_template } ) ),
			onRevs: ( revs ) => state.patch( ( s ) => withRevs( s, revs ) ),
			reload: state.reload,
		} );
	return (
		<Loaded state={ state }>
			{ ( p ) => {
				const groups = {
					ours: __( 'Rooster LMS', 'rooster-lms' ),
					elementor: __( 'Elementor', 'rooster-lms' ),
					theme: __( 'Theme', 'rooster-lms' ),
				};
				const known = p.choices.some( ( c ) => c.value === p.template );
				const options = p.choices.map( ( c ) => ( {
					value: c.value,
					label:
						( groups[ c.group ] ? groups[ c.group ] + ': ' : '' ) +
						c.label,
				} ) );
				if ( p.template && ! known ) {
					options.push( { value: p.template, label: p.template } );
				}
				return (
					<>
						<SelectField
							label={ __(
								'Course page template',
								'rooster-lms'
							) }
							name="page_template"
							lang={ api.lang }
							empty={
								p.inherited
									? sprintf(
											/* translators: %s: template key. */
											__(
												"The category's template (%s)",
												'rooster-lms'
											),
											p.inherited
									  )
									: __(
											"The category's template, else ours",
											'rooster-lms'
									  )
							}
							options={ options }
							value={ p.template }
							onCommit={ ( v ) => save( v, p.template ) }
						/>
						<TextInput
							label={ __( 'Other template', 'rooster-lms' ) }
							name="page_template_key"
							lang={ api.lang }
							maxLength={ 64 }
							placeholder="single-rooster_course-wide"
							help={ __(
								"A theme template's name (letters, digits, - and _). Empty: use the choice above.",
								'rooster-lms'
							) }
							value={ known ? '' : p.template }
							onCommit={ ( v ) => {
								const key = String( v || '' ).toLowerCase();
								if (
									key &&
									! /^[a-z0-9][a-z0-9_-]{0,63}$/.test( key )
								) {
									return Promise.reject(
										new Error(
											__(
												'Use letters, digits, - and _ only.',
												'rooster-lms'
											)
										)
									);
								}
								return save( key, p.template );
							} }
						/>
					</>
				);
			} }
		</Loaded>
	);
}
