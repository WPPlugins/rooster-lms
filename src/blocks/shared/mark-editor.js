/**
 * QT S18 (QT-PLAN §5 N10): the Mark-the-words editor, shared by the question block and the Questions designer: the
 * passage as plain text (the right words between asterisks, as in H5P's Mark the Words) and the passage as learners
 * see it, each word a button that marks or unmarks it. Changes go to onChange( passage ) (block attribute `passage`;
 * the text box on blur, the word buttons at once). Tokens: mark-words.js.
 */
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { toggleWord, tokens } from './mark-words';
import './zone-editor.scss';

/**
 * The editor.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.passage    The passage.
 * @param {Function} props.onChange   Receives the new passage.
 * @param {boolean}  [props.readOnly] Shown only.
 * @return {Element} Editor.
 */
export function MarkEditor( { passage, onChange, readOnly = false } ) {
	const id = useId();
	const [ text, setText ] = useState( passage || '' );
	useEffect( () => setText( passage || '' ), [ passage ] );
	const { parts, marked } = tokens( text );
	const count = Math.floor( parts.length / 2 );
	return (
		<div className="rooster-lms-mark-editor">
			<label
				className="rooster-lms-mark-editor__label"
				htmlFor={ `${ id }-text` }
			>
				<span>{ __( 'The text', 'rooster-lms' ) }</span>
				<textarea
					id={ `${ id }-text` }
					rows={ 5 }
					value={ text }
					readOnly={ readOnly }
					onChange={ ( e ) => setText( e.target.value ) }
					onBlur={ () =>
						text !== ( passage || '' ) && onChange( text )
					}
				/>
			</label>
			<p className="rooster-lms-zone-editor__help">
				{ __(
					'Put the right words between asterisks (The *cat* sat), or click the words below to mark them.',
					'rooster-lms'
				) }
			</p>
			{ count > 0 && (
				<p className="rooster-lms-mark-editor__words">
					{ parts.map( ( part, i ) => {
						if ( i % 2 === 0 ) {
							return <span key={ i }>{ part }</span>;
						}
						const index = Math.floor( i / 2 );
						return (
							<button
								key={ i }
								type="button"
								aria-pressed={ marked.includes( index ) }
								disabled={ readOnly }
								onClick={ () => {
									const next = toggleWord( text, index );
									setText( next );
									onChange( next );
								} }
							>
								{ part }
							</button>
						);
					} ) }
				</p>
			) }
			<p className="rooster-lms-zone-editor__help">
				{ sprintf(
					/* translators: 1: words in the text, 2: of them marked right. */
					_n(
						'%1$d word, %2$d marked right',
						'%1$d words, %2$d marked right',
						count,
						'rooster-lms'
					),
					count,
					marked.length
				) }
			</p>
		</div>
	);
}
